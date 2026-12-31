<?php

declare(strict_types=1);

use BleedingDeacons\WpMocks\Doubles\FakeWpdb;
use TicketsSharp\Support\SiteLock;

beforeEach(function (): void {
    $this->wpdb = new FakeWpdb();
    $GLOBALS['wpdb'] = $this->wpdb;
});

afterEach(function (): void {
    unset($GLOBALS['wpdb']);
});

it('says whether it got the lock', function (mixed $answer, ?bool $expected): void {
    $this->wpdb->var = $answer;

    expect((new SiteLock())->acquire())->toBe($expected);
})->with(['held' => ['1', true], 'timed out' => ['0', false], 'no answer' => [null, null]]);

it('lets go of the lock it took, named for this site', function (): void {
    $lock = new SiteLock();
    $lock->acquire();
    $lock->release();
    $this->wpdb->prefix = 'other_';
    $lock->acquire();

    [$get, $release, $other] = $this->wpdb->queries;

    expect($get)->toMatch("/^SELECT GET_LOCK\\('tickets_sharp_[0-9a-f]{32}', 10\\)$/")
        ->and($release)->toBe('SELECT RELEASE_LOCK(' . substr($get, 16, 48) . ')')
        ->and($other)->not->toBe($get);
});
