<?php

declare(strict_types=1);

namespace Clientlix\Mod\Product;

use Clientlix\Mod\Product\Entity\Product;

/**
 * Clientlix (Phase 7, #1419): "name your price". A product's settings (product.config JSON) can let the
 * client choose the price of what they order, at or above a minimum:
 *
 *   nyp_enabled    '1' to let the client choose
 *   nyp_min        the minimum, in the default currency (0 allows any amount above zero)
 *   nyp_suggested  the amount the order page starts with, in the default currency (optional)
 *
 * The client types the amount in the cart's currency; Cart add_item converts it to the default currency
 * (toDefault()) and stores it in the cart line's config as `chosen_price`. Product\Service then prices
 * the line (getProductPrice()) with it, so the order, its invoices and its renewals carry it.
 */
final class NameYourPrice
{
    public const KEY = 'chosen_price';

    /** The largest amount a client can name, in the default currency. */
    public const MAX = 1000000.0;

    /** The cart currency of this request (rate against the default currency, code), for messages. */
    private static float $rate = 1.0;

    private static string $currency = '';

    public static function useCurrency(float $rate, string $code): void
    {
        self::$rate = $rate > 0 ? $rate : 1.0;
        self::$currency = $code;
    }

    /** @return array{enabled: bool, min: float, suggested: float|null} */
    public static function settings(Product $product): array
    {
        $config = json_decode((string) $product->getConfig(), true);
        $config = is_array($config) ? $config : [];
        $min = max(0.0, (float) ($config['nyp_min'] ?? 0));
        $suggested = isset($config['nyp_suggested']) && is_numeric($config['nyp_suggested']) && (float) $config['nyp_suggested'] > 0
            ? max($min, (float) $config['nyp_suggested']) : null;

        return ['enabled' => (string) ($config['nyp_enabled'] ?? '0') === '1', 'min' => $min, 'suggested' => $suggested];
    }

    /**
     * Converts an amount the client typed in a currency (rate against the default currency) to the
     * default currency, or null when it is not a number.
     */
    public static function toDefault(mixed $amount, float $rate): ?float
    {
        if (is_string($amount)) {
            $amount = str_replace([',', ' '], '', trim($amount));
        }
        if (!is_numeric($amount) || $rate <= 0) {
            return null;
        }

        return round((float) $amount / $rate, 8);
    }

    /**
     * Checks the chosen price of a cart line's config (default currency) against the product's settings.
     * Without the setting the key is removed; with it the amount must be at least the minimum and above 0.
     *
     * @throws \Clientlix\InformationException
     */
    public static function check(Product $product, array $config, ?float $rate = null, ?string $currency = null): array
    {
        $rate ??= self::$rate;
        $currency ??= self::$currency;
        $settings = self::settings($product);
        if (!$settings['enabled'] || $product->getType() === Service::DOMAIN) {
            unset($config[self::KEY]);

            return $config;
        }
        if (!array_key_exists(self::KEY, $config) || $config[self::KEY] === '' || $config[self::KEY] === null) {
            if ($settings['suggested'] !== null) {
                $config[self::KEY] = $settings['suggested'];

                return $config;
            }
            if ($settings['min'] > 0) {
                $config[self::KEY] = $settings['min'];

                return $config;
            }

            throw new \Clientlix\InformationException('Enter the price you want to pay.');
        }

        $amount = is_numeric($config[self::KEY]) ? (float) $config[self::KEY] : null;
        // A cent of rounding in the client's currency does not count against the minimum.
        $tolerance = 0.005 / max($rate, 0.000001);
        if ($amount === null || $amount <= 0 || $amount + $tolerance < $settings['min']) {
            $min = round($settings['min'] * $rate, 2);
            throw new \Clientlix\InformationException('The price must be at least :amount.', [':amount' => trim(number_format($min, 2, '.', '') . ' ' . $currency)]);
        }
        if ($amount > self::MAX) {
            throw new \Clientlix\InformationException('That price is too high.');
        }
        $config[self::KEY] = round($amount, 8);

        return $config;
    }

    /** The chosen price of a line's config when the product lets the client choose, else null. */
    public static function chosen(Product $product, ?array $config): ?float
    {
        if ($config === null || !isset($config[self::KEY]) || !is_numeric($config[self::KEY]) || !self::settings($product)['enabled']) {
            return null;
        }

        return max(0.0, (float) $config[self::KEY]);
    }
}
