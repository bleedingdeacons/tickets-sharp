<?php

declare(strict_types=1);

namespace TicketsSharp\Orders;

use Exception;
use TicketsSharp\Attendees\AttendeeStore;
use TicketsSharp\Commerce\Availability;
use TicketsSharp\Commerce\CartCapacity;
use TicketsSharp\Commerce\Provider;
use TicketsSharp\Commerce\TicketProducts;
use TicketsSharp\Integration\Shop;
use TicketsSharp\Stock\SharedCapacity;
use TicketsSharp\Support\SiteLock;
use WC_Order;
use WC_Order_Item_Product;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Gives an order its seats, or refuses it, before any payment is taken.
 *
 * {@see Availability} checks the cart, but the seats are only held once the
 * order's attendees exist. Two people paying for the last ticket at the same
 * moment could both pass that check. So the last check and the creation of the
 * attendees happen here together, one order at a time.
 *
 * Seats are counted afresh from the database: this request may have read them
 * for the cart check, before the order ahead of it took the last one. The
 * order's own attendees are left out, because it can have them already: the
 * block checkout sets the order's status first, and a retried payment reuses
 * the order.
 */
class SeatGuard
{
    public function __construct(
        private readonly AttendeeStore $store,
        private readonly StatusMap $statuses,
        private readonly TicketProducts $products,
        private readonly Provider $provider,
        private readonly SharedCapacity $shared,
        private readonly Availability $availability,
        private readonly SiteLock $lock,
        private readonly Shop $shop,
    ) {
    }

    /**
     * @param callable(): mixed $createAttendees Creates the order's attendees, if it has none yet.
     * @throws Exception With a message for the buyer when the seats are gone. WooCommerce
     *                   shows it on the checkout and takes no payment.
     */
    public function claim(WC_Order $order, callable $createAttendees): void
    {
        $requested = $this->ticketQuantities($order);
        if ($requested === []) {
            $createAttendees();
            return;
        }

        $locked = $this->lock->acquire();
        if ($locked === false) {
            $this->refuse($order, __('Sorry, a lot of people are buying tickets at the moment. Please try again.', 'tickets-sharp'));
        }

        try {
            $problems = $this->problems($order->get_id(), $requested);
            if ($problems !== []) {
                // Refused with the lock still held, so any seats this order
                // already had are free again before the next one is counted.
                $this->refuse($order, implode(' ', array_map([$this->availability, 'message'], $problems)));
            }

            $createAttendees();
        } finally {
            if ($locked === true) {
                $this->lock->release();
            }
        }
    }

    /**
     * Cancelled rather than left pending: a pending order can still be paid
     * from its payment link, without another look at the seats.
     *
     * @throws Exception
     */
    private function refuse(WC_Order $order, string $message): never
    {
        $order->update_status(StatusMap::CANCELLED, __('Tickets Sharp: the tickets were no longer available when this order was placed.', 'tickets-sharp'));

        throw $this->shop->checkoutError($message);
    }

    /**
     * @return array<int, int> Product ID => tickets wanted.
     */
    private function ticketQuantities(WC_Order $order): array
    {
        $quantities = [];
        foreach ($order->get_items('line_item') as $item) {
            if (! $item instanceof WC_Order_Item_Product) {
                continue;
            }
            $productId = $item->get_product_id();
            $quantity = (int) $item->get_quantity();
            if ($quantity > 0 && $this->products->eventFor($productId) > 0) {
                $quantities[$productId] = ($quantities[$productId] ?? 0) + $quantity;
            }
        }

        return $quantities;
    }

    /**
     * @param array<int, int> $requested
     * @return list<array{product: int, event: int, allowed: int, reason: string, name: string}>
     */
    private function problems(int $orderId, array $requested): array
    {
        $events = [];
        foreach (array_keys($requested) as $productId) {
            $eventId = $this->products->eventFor($productId);
            if (! isset($events[$eventId])) {
                $ids = $this->provider->get_tickets_ids($eventId);
                $events[$eventId] = array_values(array_filter(is_array($ids) ? $ids : [], [$this->shared, 'isShared']));
            }
        }

        $held = $this->heldByOthers($orderId, array_unique(array_merge(array_keys($requested), ...array_values($events))));

        $sharedLeft = [];
        foreach ($events as $eventId => $sharedIds) {
            $capacity = $this->shared->capacity($eventId);
            $sharedLeft[$eventId] = $capacity < 0
                ? CartCapacity::UNLIMITED
                : max(0, $capacity - array_sum(array_intersect_key($held, array_flip($sharedIds))));
        }

        $tickets = [];
        foreach (array_keys($requested) as $productId) {
            $eventId = $this->products->eventFor($productId);
            $capacity = $this->shared->ownCapacity($productId, $eventId);
            $tickets[$productId] = [
                'available' => $capacity < 0 ? CartCapacity::UNLIMITED : max(0, $capacity - ($held[$productId] ?? 0)),
                'shared' => $this->shared->isShared($productId),
                'event' => $eventId,
                'name' => get_the_title($productId),
            ];
        }

        return CartCapacity::problems($requested, $tickets, $sharedLeft);
    }

    /**
     * @param array<int> $productIds
     * @return array<int, int> Product ID => seats held by every other order.
     */
    private function heldByOthers(int $orderId, array $productIds): array
    {
        $held = [];
        foreach ($this->store->currentSeats(array_values($productIds)) as $seat) {
            if ($seat['order'] !== $orderId && $this->statuses->holdsSeat($seat['status'], max(0, time() - $seat['created']))) {
                $held[$seat['product']] = ($held[$seat['product']] ?? 0) + 1;
            }
        }

        return $held;
    }
}
