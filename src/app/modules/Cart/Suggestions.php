<?php

declare(strict_types=1);

namespace Clientlix\Mod\Cart;

use Clientlix\Mod\Product\Entity\Product;

/**
 * Clientlix (Phase 7, #556): the cart's own housekeeping and suggestions.
 *
 * Suggestions: each product's settings can list suggested products (config suggest_ids). The cart
 * page shows up to LIMIT of them for what is in the cart, in the order the cart's products list them,
 * leaving out products already in the cart and anything the visitor cannot order (inactive, hidden,
 * add-ons, not offered on this site).
 *
 * Purge: guest carts unused for the days set in Orders > Settings (cart_purge_days, 30 when unset,
 * 0 keeps every cart) are removed on the cron run.
 */
final class Suggestions
{
    public const LIMIT = 4;
    public const PURGE_DAYS = 30;

    /**
     * @param list<int> $cartProductIds the product ids in the cart, in cart order
     *
     * @return list<array{id: int, title: string, slug: string, url: string}>
     */
    public static function forProducts(\Pimple\Container $di, array $cartProductIds): array
    {
        $productService = $di['mod_service']('product');
        $inCart = array_flip(array_map(intval(...), $cartProductIds));
        $wanted = [];
        foreach (array_keys($inCart) as $productId) {
            $product = $productService->getProductRepository()->find($productId);
            if (!$product instanceof Product) {
                continue;
            }
            $config = json_decode((string) $product->getConfig(), true);
            foreach ((array) ($config['suggest_ids'] ?? []) as $id) {
                $id = (int) $id;
                if ($id > 0 && !isset($inCart[$id])) {
                    $wanted[$id] = true;
                }
            }
        }

        $result = [];
        foreach (array_keys($wanted) as $id) {
            $product = $productService->findOneActiveById($id);
            if (!$product instanceof Product || $product->isHidden() || $product->isAddon()) {
                continue;
            }
            $slug = (string) ($product->getSlug() ?: $product->getId());
            $result[] = [
                'id' => (int) $product->getId(),
                'title' => (string) $product->getTitle(),
                'slug' => $slug,
                'url' => $di['url']->link('order/' . $slug),
            ];
            if (count($result) >= self::LIMIT) {
                break;
            }
        }

        return $result;
    }

    public static function purgeDays(\Pimple\Container $di): int
    {
        try {
            $days = $di['mod_config']('order')['cart_purge_days'] ?? null;
        } catch (\Throwable) {
            $days = null;
        }

        return $days === null || $days === '' ? self::PURGE_DAYS : max(0, min(3650, (int) $days));
    }

    /**
     * Removes carts (and their items) not changed for the given days. A cart without dates counts
     * from now, so it is never removed on the run that first sees it.
     *
     * @return int the number of carts removed
     */
    public static function purge(\Pimple\Container $di, ?int $days = null, ?string $now = null): int
    {
        $days ??= self::purgeDays($di);
        if ($days <= 0) {
            return 0;
        }
        $dbal = $di['dbal'];
        $before = date('Y-m-d H:i:s', strtotime($now ?? 'now') - $days * 86400);
        $removed = 0;
        do {
            $ids = array_map(intval(...), $dbal->fetchFirstColumn(
                'SELECT id FROM cart WHERE COALESCE(updated_at, created_at) IS NOT NULL AND COALESCE(updated_at, created_at) < ? ORDER BY id LIMIT 500',
                [$before],
            ));
            if ($ids === []) {
                break;
            }
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $dbal->executeStatement("DELETE FROM cart_product WHERE cart_id IN ($marks)", $ids);
            $removed += (int) $dbal->executeStatement("DELETE FROM cart WHERE id IN ($marks)", $ids);
        } while (count($ids) === 500);

        return $removed;
    }
}
