<?php

declare(strict_types=1);

namespace Clientlix\Mod\Product;

/**
 * Clientlix (Phase 7, #1037): the saving a longer billing cycle gives over paying monthly, worked out
 * once on the server so the store, the order page and the cart show the same number.
 *
 * The saving is 1 - cycle price / (monthly price x months), rounded to a whole percent. A cycle
 * saves nothing (0) when the monthly price or the cycle price is not above zero, when the cycle is
 * not longer than a month, or when it costs as much or more than paying monthly.
 */
final class Savings
{
    /** The Orders settings key that shows the savings ('1' or '0', on when missing). */
    public const SETTING = 'show_savings';

    public const MONTHS = ['1W' => 0.25, '1M' => 1, '3M' => 3, '6M' => 6, '1Y' => 12, '2Y' => 24, '3Y' => 36];

    public static function percent(float $monthly, float $price, string $cycle): int
    {
        $months = self::MONTHS[$cycle] ?? 0;
        if ($monthly <= 0 || $price <= 0 || $months <= 1) {
            return 0;
        }

        return max(0, (int) round((1 - $price / ($monthly * $months)) * 100));
    }

    /**
     * Adds 'save' (whole percent) to each cycle of a recurrent pricing array (code => [price, enabled]).
     * The monthly price counts only when the monthly cycle is enabled.
     */
    public static function annotate(array $periods): array
    {
        $monthly = !empty($periods['1M']['enabled']) ? (float) ($periods['1M']['price'] ?? 0) : 0.0;
        foreach ($periods as $code => $row) {
            if (is_array($row)) {
                $periods[$code]['save'] = !empty($row['enabled']) ? self::percent($monthly, (float) ($row['price'] ?? 0), (string) $code) : 0;
            }
        }

        return $periods;
    }

    public static function shown(\Pimple\Container $di): bool
    {
        try {
            return (string) ($di['mod_config']('order')[self::SETTING] ?? '1') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }
}
