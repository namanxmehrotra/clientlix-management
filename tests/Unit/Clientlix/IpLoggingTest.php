<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #254): saving people's IP addresses whole, masked or not at all.
 */

use Clientlix\IpLogging;

afterEach(function (): void {
    IpLogging::$mode = null;
});

test('masked keeps the network: IPv4 /24 and IPv6 /48', function (): void {
    expect(IpLogging::mask('203.0.113.57'))->toBe('203.0.113.0')
        ->and(IpLogging::mask('2001:db8:1:2:3::9'))->toBe('2001:db8:1::')
        ->and(IpLogging::mask('not an ip'))->toBe('not an ip');
});

test('the mode decides what is saved', function (string $mode, ?string $saved): void {
    IpLogging::$mode = $mode;
    expect(IpLogging::store(null, '198.51.100.20'))->toBe($saved)
        ->and(IpLogging::store(null, null))->toBeNull()
        ->and(IpLogging::store(null, ''))->toBe('');
})->with([
    'full' => ['full', '198.51.100.20'],
    'masked' => ['masked', '198.51.100.0'],
    'off' => ['off', null],
]);

test('the client setting is read, and an unknown or missing one means full', function (): void {
    $di = new Pimple\Container();
    $di['mod_config'] = $di->protect(fn (string $m): array => ['ip_logging' => 'masked']);
    expect(IpLogging::mode($di))->toBe('masked');

    $di2 = new Pimple\Container();
    $di2['mod_config'] = $di2->protect(fn (string $m): array => ['ip_logging' => 'everything']);
    expect(IpLogging::mode($di2))->toBe('full')
        ->and(IpLogging::mode(null))->toBe('full');
});
