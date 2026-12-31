<?php

declare(strict_types=1);

namespace TicketsSharp\Support;

if (! defined('ABSPATH')) {
    exit;
}

/**
 * A lock one request at a time can hold, kept by the database server.
 *
 * MySQL's GET_LOCK() rather than a row or a transient: it is taken in one
 * step, waits its turn, and lets go by itself if the request dies.
 */
class SiteLock
{
    public const WAIT_SECONDS = 10;

    /**
     * @return bool|null True once held, false when others kept it for the whole
     *                   wait, null when the database could not say (then there
     *                   is no lock, and nothing to release).
     */
    public function acquire(): ?bool
    {
        global $wpdb;

        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $this->name(), self::WAIT_SECONDS));

        return is_numeric($got) ? (int) $got === 1 : null;
    }

    public function release(): void
    {
        global $wpdb;

        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $this->name()));
    }

    /** Lock names belong to the whole database server, so this one names the site. */
    private function name(): string
    {
        global $wpdb;

        return 'tickets_sharp_' . md5((defined('DB_NAME') ? (string) DB_NAME : '') . '|' . $wpdb->prefix);
    }
}
