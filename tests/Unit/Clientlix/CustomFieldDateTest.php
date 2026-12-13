<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #1386): the Date custom client field type.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Client\CustomFields;

test('a Date field takes real calendar dates written YYYY-MM-DD only', function (): void {
    expect(CustomFields::isDate('2026-12-13'))->toBeTrue()
        ->and(CustomFields::isDate('2024-02-29'))->toBeTrue()
        ->and(CustomFields::isDate('2025-02-29'))->toBeFalse()
        ->and(CustomFields::isDate('13/12/2026'))->toBeFalse()
        ->and(CustomFields::isDate('2026-1-5'))->toBeFalse()
        ->and(CustomFields::isDate('0999-01-01'))->toBeFalse();
});

test('the sign-up refuses a Date answer that is not a date and keeps one that is', function (): void {
    $config = ['custom_fields' => ['custom_1' => ['title' => 'Birthday', 'active' => '1', 'type' => 'date', 'show_order' => '1']]];
    expect(CustomFields::all($config)['custom_1']['type'])->toBe('date');
    expect(CustomFields::input($config, ['custom_1' => '2000-05-17'], CustomFields::STAFF))->toBe(['custom_1' => '2000-05-17']);
    expect(fn () => CustomFields::input($config, ['custom_1' => 'yesterday'], CustomFields::STAFF))->toThrow(InformationException::class);
});

test('a ticked Checkbox answer is anything but blank, 0, off, false or no', function (): void {
    foreach (['on', '1', 'yes', 'Yes'] as $on) {
        expect(CustomFields::ticked($on))->toBeTrue();
    }
    foreach (['', '0', 'off', 'OFF', 'false', 'no', ' '] as $off) {
        expect(CustomFields::ticked($off))->toBeFalse();
    }
});
