<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 7, #64): Seo\Meta, the canonical address and the JSON-LD of public pages.
 */

use Clientlix\Mod\Seo\Meta;

test('the canonical address is the site address and the path, without the query', function (): void {
    expect(Meta::canonical('https://my.medialix.in/', '/order/hosting?period=1Y&promo=X'))->toBe('https://my.medialix.in/order/hosting')
        ->and(Meta::canonical('https://my.medialix.in/billing/', '/news'))->toBe('https://my.medialix.in/billing/news')
        ->and(Meta::canonical('https://my.medialix.in', ''))->toBe('https://my.medialix.in/');
});

test('the Organization JSON-LD has the name and an http(s) logo, and cannot close its script tag', function (): void {
    $json = Meta::organization(['name' => 'Medialix </script><script>alert(1)</script>', 'logo_url' => 'javascript:x'], 'https://my.medialix.in/');
    expect($json)->not->toContain('</script>')->not->toContain('<')
        ->and(json_decode($json, true))->toBe(['@context' => 'https://schema.org', '@type' => 'Organization', 'url' => 'https://my.medialix.in/', 'name' => 'Medialix </script><script>alert(1)</script>']);

    expect(json_decode(Meta::organization(['name' => 'Medialix', 'logo_url' => 'https://my.medialix.in/logo.png'], 'https://my.medialix.in/'), true)['logo'])->toBe('https://my.medialix.in/logo.png');
});

test('a product carries one offer per price, in the currency shown', function (): void {
    $one = json_decode(Meta::product('Hosting', '<p>Fast</p>', 'https://x/order/h', [['price' => 1500, 'cycle' => '1Y']], 'INR'), true);
    expect($one['offers'])->toMatchArray(['@type' => 'Offer', 'price' => '1500.00', 'priceCurrency' => 'INR', 'name' => '1Y'])
        ->and($one['description'])->toBe('Fast');

    $two = json_decode(Meta::product('Hosting', '', 'https://x/order/h', [['price' => 150], ['price' => 1500]], 'INR'), true);
    expect($two['offers'])->toHaveCount(2)->and($two)->not->toHaveKey('description');
});
