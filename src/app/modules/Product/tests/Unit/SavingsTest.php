<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 7, #1037): Product\Savings, the saving of a longer billing cycle over monthly.
 */

use Clientlix\Mod\Product\Savings;

test('a yearly price below twelve months saves the difference, rounded', function (): void {
    expect(Savings::percent(10.0, 100.0, '1Y'))->toBe(17)
        ->and(Savings::percent(10.0, 27.0, '3M'))->toBe(10)
        ->and(Savings::percent(10.0, 120.0, '1Y'))->toBe(0)
        ->and(Savings::percent(10.0, 130.0, '1Y'))->toBe(0);
});

test('free prices, monthly and weekly cycles save nothing', function (): void {
    expect(Savings::percent(0.0, 100.0, '1Y'))->toBe(0)
        ->and(Savings::percent(10.0, 0.0, '1Y'))->toBe(0)
        ->and(Savings::percent(10.0, 10.0, '1M'))->toBe(0)
        ->and(Savings::percent(10.0, 2.0, '1W'))->toBe(0)
        ->and(Savings::percent(10.0, 2.0, 'XX'))->toBe(0);
});

test('annotate adds a saving to every cycle, using the monthly price only when it is on', function (): void {
    $periods = Savings::annotate([
        '1M' => ['price' => 10, 'enabled' => true],
        '1Y' => ['price' => 96, 'enabled' => true],
        '2Y' => ['price' => 150, 'enabled' => false],
    ]);
    expect($periods['1M']['save'])->toBe(0)
        ->and($periods['1Y']['save'])->toBe(20)
        ->and($periods['2Y']['save'])->toBe(0);

    $off = Savings::annotate(['1M' => ['price' => 10, 'enabled' => false], '1Y' => ['price' => 96, 'enabled' => true]]);
    expect($off['1Y']['save'])->toBe(0);
});

test('the setting is on unless the Orders settings turn it off', function (): void {
    $di = new Pimple\Container();
    $di['mod_config'] = $di->protect(fn (string $mod): array => []);
    expect(Savings::shown($di))->toBeTrue();

    $di['mod_config'] = $di->protect(fn (string $mod): array => ['show_savings' => '0']);
    expect(Savings::shown($di))->toBeFalse();
});
