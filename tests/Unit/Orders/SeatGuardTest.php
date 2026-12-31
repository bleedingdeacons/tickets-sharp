<?php

declare(strict_types=1);

use BleedingDeacons\WpMocks\Doubles\FakeWpdb;
use Brain\Monkey\Functions;
use TicketsSharp\Attendees\AttendeeStore;
use TicketsSharp\Commerce\Availability;
use TicketsSharp\Commerce\Provider;
use TicketsSharp\Commerce\TicketProducts;
use TicketsSharp\Integration\Shop;
use TicketsSharp\Orders\SeatGuard;
use TicketsSharp\Orders\StatusMap;
use TicketsSharp\Stock\SharedCapacity;
use TicketsSharp\Support\Settings;
use TicketsSharp\Support\SiteLock;
use TicketsSharp\Tests\Support\Make;

/** A row as AttendeeStore::currentSeats() returns it. */
function heldSeat(int $product, int $order, string $status = 'pending', int $age = 0): array
{
    return ['product' => $product, 'order' => $order, 'status' => $status, 'created' => time() - $age];
}

beforeEach(function (): void {
    Functions\when('get_the_title')->alias(static fn (int $id): string => 'Ticket ' . $id);

    // Event 10 sells tickets 5 and 6.
    $products = Mockery::mock(TicketProducts::class);
    $products->shouldReceive('eventFor')->andReturnUsing(static fn (int $id): int => in_array($id, [5, 6], true) ? 10 : 0);
    $provider = Mockery::mock(Provider::class);
    $provider->shouldReceive('get_tickets_ids')->with(10)->andReturn([5, 6]);

    $this->store = Mockery::mock(AttendeeStore::class);
    $this->shared = Mockery::mock(SharedCapacity::class);
    $this->shared->shouldReceive('isShared')->andReturn(false)->byDefault();
    $this->shared->shouldReceive('capacity')->andReturn(-1)->byDefault();
    $this->shared->shouldReceive('ownCapacity')->andReturn(2)->byDefault();
    $this->lock = Mockery::mock(SiteLock::class);
    $this->lock->shouldReceive('acquire')->andReturn(true)->byDefault();
    $this->lock->shouldReceive('release')->byDefault();

    $this->created = 0;
    $this->create = function (): void {
        ++$this->created;
    };

    $shop = new Shop();
    $this->guard = new SeatGuard(
        $this->store,
        new StatusMap(new Settings()),
        $products,
        $provider,
        $this->shared,
        new Availability($provider, $products, $this->shared, $shop),
        $this->lock,
        $shop,
    );
});

it('creates the attendees while it holds the lock', function (): void {
    $this->lock->shouldReceive('acquire')->once()->globally()->ordered()->andReturn(true);
    $this->store->shouldReceive('currentSeats')->once()->globally()->ordered()->with([5])->andReturn([heldSeat(5, 800)]);
    $create = Mockery::mock();
    $create->shouldReceive('run')->once()->globally()->ordered();
    $this->lock->shouldReceive('release')->once()->globally()->ordered();
    $order = Make::order(900, [], [Make::item(1, 5, 1)]);

    $this->guard->claim($order, [$create, 'run']);

    expect($order->get_status())->toBe('pending');
});

it('refuses and cancels the order that came second', function (): void {
    $this->store->shouldReceive('currentSeats')->andReturn([heldSeat(5, 800), heldSeat(5, 801, 'processing')]);
    $order = Make::order(900, [], [Make::item(1, 5, 1)]);
    // Cancelled before the next order is let in, so its seats are not counted against that one.
    $this->lock->shouldReceive('release')->once()->andReturnUsing(function () use ($order): void {
        expect($order->get_status())->toBe('cancelled');
    });

    expect(fn () => $this->guard->claim($order, $this->create))->toThrow(Exception::class, 'Sorry, "Ticket 5" is sold out.')
        ->and($this->created)->toBe(0)
        ->and($order->notes)->toHaveCount(1);
});

it('counts one basket line for line, and says how many are left', function (): void {
    $this->store->shouldReceive('currentSeats')->andReturn([heldSeat(5, 800)]);
    $order = Make::order(900, [], [Make::item(1, 5, 1), Make::item(2, 5, 1)]);

    expect(fn () => $this->guard->claim($order, $this->create))->toThrow(Exception::class, 'only 1 of "Ticket 5"');
});

it('does not count the order\'s own seats, or ones given up', function (): void {
    $this->store->shouldReceive('currentSeats')->andReturn([
        heldSeat(5, 900),
        heldSeat(5, 900),
        heldSeat(5, 801, 'cancelled'),
        heldSeat(5, 802, 'failed'),
        heldSeat(5, 803, 'pending', 7 * DAY_IN_SECONDS),
    ]);

    $this->guard->claim(Make::order(900, [], [Make::item(1, 5, 2)]), $this->create);

    expect($this->created)->toBe(1);
});

it('counts seats shared between an event\'s tickets', function (int $capacity, bool $sold): void {
    $this->shared->shouldReceive('isShared')->andReturn(true);
    $this->shared->shouldReceive('capacity')->with(10)->andReturn($capacity);
    $this->shared->shouldReceive('ownCapacity')->andReturn(-1);
    $this->store->shouldReceive('currentSeats')->once()->with([5, 6])->andReturn([heldSeat(6, 800), heldSeat(5, 801)]);
    $order = Make::order(900, [], [Make::item(1, 5, 1), Make::item(2, 6, 1)]);
    $claim = fn () => $this->guard->claim($order, $this->create);

    $sold ? $claim() : expect($claim)->toThrow(Exception::class, 'only 1 tickets are left for this event');

    expect($this->created)->toBe($sold ? 1 : 0);
})->with(['enough' => [4, true], 'one short' => [3, false]]);

it('sells any number of an unlimited ticket', function (): void {
    $this->shared->shouldReceive('ownCapacity')->andReturn(-1);
    $this->store->shouldReceive('currentSeats')->andReturn([heldSeat(5, 800)]);

    $this->guard->claim(Make::order(900, [], [Make::item(1, 5, 500)]), $this->create);

    expect($this->created)->toBe(1);
});

it('does not lock for an order without tickets', function (): void {
    $this->lock->shouldReceive('acquire')->never();

    $this->guard->claim(Make::order(900, [], [Make::item(1, 99, 1), new WC_Order_Item()]), $this->create);

    expect($this->created)->toBe(1);
});

it('refuses when its turn never comes, and releases nothing', function (): void {
    $this->lock->shouldReceive('acquire')->andReturn(false);
    $this->lock->shouldReceive('release')->never();
    $order = Make::order(900, [], [Make::item(1, 5, 1)]);

    expect(fn () => $this->guard->claim($order, $this->create))->toThrow(Exception::class, 'Please try again')
        ->and($order->get_status())->toBe('cancelled')
        ->and($this->created)->toBe(0);
});

it('still checks the seats when the database has no locks to give', function (): void {
    $this->lock->shouldReceive('acquire')->andReturn(null);
    $this->lock->shouldReceive('release')->never();
    $this->store->shouldReceive('currentSeats')->andReturn([heldSeat(5, 800), heldSeat(5, 801)]);

    expect(fn () => $this->guard->claim(Make::order(900, [], [Make::item(1, 5, 1)]), $this->create))->toThrow(Exception::class);
});

it('lets go of the lock when creating the attendees fails', function (): void {
    $this->store->shouldReceive('currentSeats')->andReturn([]);
    $this->lock->shouldReceive('release')->once();

    expect(fn () => $this->guard->claim(Make::order(900, [], [Make::item(1, 5, 1)]), static fn () => throw new RuntimeException('no')))
        ->toThrow(RuntimeException::class);
});

it('gives the block checkout an error it can show', function (): void {
    $error = (new Shop())->checkoutError('Sold out');

    expect($error)->toBeInstanceOf(\Automattic\WooCommerce\StoreApi\Exceptions\RouteException::class)
        ->and($error->getErrorCode())->toBe('tsharp_ticket_unavailable')
        ->and($error->getCode())->toBe(409)
        ->and($error->getMessage())->toBe('Sold out');
});

it('reads who has a seat straight from the database', function (): void {
    $wpdb = new FakeWpdb();
    $GLOBALS['wpdb'] = $wpdb;
    $wpdb->results = [
        ['product' => '5', 'sale' => '800', 'status' => 'pending', 'created' => '2026-01-02 03:04:05'],
        ['product' => '5', 'sale' => null, 'status' => null, 'created' => 'nonsense'],
    ];

    try {
        $seats = (new AttendeeStore())->currentSeats([5, 6]);

        expect((new AttendeeStore())->currentSeats([]))->toBe([])
            ->and($wpdb->queries)->toHaveCount(1)
            ->and($wpdb->lastQuery())->toContain("IN ('5', '6')")
            ->and($seats[0])->toBe(['product' => 5, 'order' => 800, 'status' => 'pending', 'created' => 1767323045])
            ->and($seats[1]['order'])->toBe(0)
            ->and($seats[1]['created'])->toBeGreaterThan(1767323045);
    } finally {
        unset($GLOBALS['wpdb']);
    }
});
