<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 7, #556): Cart\Suggestions, the purge of unused carts and the cart's suggestions.
 */

use Clientlix\Mod\Cart\Suggestions;
use Clientlix\Mod\Product\Entity\Product;
use Doctrine\DBAL\DriverManager;

function cartPurgeDi(array $orderConfig = []): Pimple\Container
{
    $db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE cart (id INTEGER PRIMARY KEY, session_id TEXT, created_at TEXT, updated_at TEXT)');
    $db->executeStatement('CREATE TABLE cart_product (id INTEGER PRIMARY KEY, cart_id INTEGER, product_id INTEGER, config TEXT)');
    $db->executeStatement("INSERT INTO cart VALUES (1, 'a', '2026-01-01 00:00:00', '2026-01-02 00:00:00'), (2, 'b', '2026-01-01 00:00:00', '2026-03-01 00:00:00'), (3, 'c', '2026-01-01 00:00:00', NULL), (4, 'd', NULL, NULL)");
    $db->executeStatement('INSERT INTO cart_product VALUES (1, 1, 5, NULL), (2, 2, 5, NULL), (3, 3, 5, NULL)');
    $di = new Pimple\Container();
    $di['dbal'] = $db;
    $di['mod_config'] = $di->protect(fn (string $mod): array => $orderConfig);

    return $di;
}

test('carts unused for the days are removed with their items; dateless carts stay', function (): void {
    $di = cartPurgeDi();
    expect(Suggestions::purge($di, 30, '2026-03-05 00:00:00'))->toBe(2);
    expect($di['dbal']->fetchFirstColumn('SELECT id FROM cart ORDER BY id'))->toEqual([2, 4])
        ->and($di['dbal']->fetchFirstColumn('SELECT cart_id FROM cart_product'))->toEqual([2]);
});

test('0 days keeps every cart; the setting defaults to 30', function (): void {
    expect(Suggestions::purge(cartPurgeDi(), 0, '2030-01-01 00:00:00'))->toBe(0)
        ->and(Suggestions::purgeDays(cartPurgeDi()))->toBe(30)
        ->and(Suggestions::purgeDays(cartPurgeDi(['cart_purge_days' => '0'])))->toBe(0)
        ->and(Suggestions::purgeDays(cartPurgeDi(['cart_purge_days' => '7'])))->toBe(7);
});

test('suggestions leave out what is in the cart and what cannot be ordered, at most four', function (): void {
    $make = function (int $id, array $config = [], bool $hidden = false): Product {
        $product = Mockery::mock(Product::class);
        $product->allows(['getId' => $id, 'getConfig' => json_encode($config), 'isHidden' => $hidden, 'isAddon' => false, 'getSlug' => 'p' . $id, 'getTitle' => 'Product ' . $id]);

        return $product;
    };
    $catalog = [
        1 => $make(1, ['suggest_ids' => [2, 3, 4, 5, 6, 7, 8]]),
        2 => $make(2), 3 => $make(3, [], true), 5 => $make(5), 6 => $make(6), 7 => $make(7), 8 => $make(8),
    ];
    $repository = Mockery::mock();
    $repository->allows('find')->andReturnUsing(fn (int $id) => $catalog[$id] ?? null);
    $service = Mockery::mock();
    $service->allows('getProductRepository')->andReturn($repository);
    $service->allows('findOneActiveById')->andReturnUsing(fn (int $id) => $catalog[$id] ?? null); // 4 is not orderable
    $url = Mockery::mock();
    $url->allows('link')->andReturnUsing(fn (string $path) => 'https://billing.example/' . $path);
    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn () => $service);
    $di['url'] = $url;

    $result = Suggestions::forProducts($di, [1, 5]);
    expect(array_column($result, 'id'))->toBe([2, 6, 7, 8])
        ->and($result[0]['url'])->toBe('https://billing.example/order/p2');
});
