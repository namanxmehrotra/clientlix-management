<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 7, #1419): Product\NameYourPrice, the price a client names on the order page.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Product\Entity\Product;
use Clientlix\Mod\Product\NameYourPrice;

function nypProduct(array $config, string $type = 'custom'): Product
{
    $product = new Product();
    $product->setType($type);
    $product->setConfig(json_encode($config));

    return $product;
}

test('without the setting a chosen price is dropped', function (): void {
    $config = NameYourPrice::check(nypProduct([]), ['chosen_price' => 1, 'period' => '1M']);
    expect($config)->toBe(['period' => '1M'])
        ->and(NameYourPrice::chosen(nypProduct([]), ['chosen_price' => 5]))->toBeNull();
});

test('a price at or above the minimum is kept, below it is refused', function (): void {
    $product = nypProduct(['nyp_enabled' => '1', 'nyp_min' => 1000]);
    expect(NameYourPrice::check($product, ['chosen_price' => 1500])['chosen_price'])->toBe(1500.0)
        ->and(NameYourPrice::check($product, ['chosen_price' => '1000'])['chosen_price'])->toBe(1000.0)
        ->and(NameYourPrice::chosen($product, ['chosen_price' => 1500]))->toBe(1500.0);

    expect(fn () => NameYourPrice::check($product, ['chosen_price' => 999.5], 1.0, 'INR'))
        ->toThrow(InformationException::class, 'The price must be at least 1000.00 INR.');
    expect(fn () => NameYourPrice::check($product, ['chosen_price' => 'invalid']))->toThrow(InformationException::class);
    expect(fn () => NameYourPrice::check($product, ['chosen_price' => 2000000]))->toThrow(InformationException::class);
});

test('a price in another currency counts at its rate, with a cent of rounding allowed', function (): void {
    $product = nypProduct(['nyp_enabled' => '1', 'nyp_min' => 10]);
    $default = NameYourPrice::toDefault('9.20', 0.92); // 9.20 EUR is 10 in the default currency
    expect($default)->toBe(10.0)
        ->and(NameYourPrice::check($product, ['chosen_price' => NameYourPrice::toDefault('9.195', 0.92)], 0.92)['chosen_price'])->toBeFloat()
        ->and(NameYourPrice::toDefault('1,500', 1.0))->toBe(1500.0)
        ->and(NameYourPrice::toDefault('abc', 1.0))->toBeNull();
});

test('a missing price takes the suggested one, then the minimum, else asks for one', function (): void {
    expect(NameYourPrice::check(nypProduct(['nyp_enabled' => '1', 'nyp_min' => 5, 'nyp_suggested' => 20]), [])['chosen_price'])->toBe(20.0)
        ->and(NameYourPrice::check(nypProduct(['nyp_enabled' => '1', 'nyp_min' => 5]), [])['chosen_price'])->toBe(5.0);
    expect(fn () => NameYourPrice::check(nypProduct(['nyp_enabled' => '1']), []))->toThrow(InformationException::class, 'Enter the price you want to pay.');
});

test('a suggested price below the minimum is raised to it; domains never take a named price', function (): void {
    expect(NameYourPrice::settings(nypProduct(['nyp_enabled' => '1', 'nyp_min' => 50, 'nyp_suggested' => 10]))['suggested'])->toBe(50.0);
    expect(NameYourPrice::check(nypProduct(['nyp_enabled' => '1'], 'domain'), ['chosen_price' => 5]))->toBe([]);
});
