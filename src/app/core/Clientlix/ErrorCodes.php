<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * Clientlix (Phase 8, #195): error codes with a help link. An error's code tells where it comes from:
 *
 *   0001-1999  core (0xxx): sign-in, permissions, the API, forms and the rest of Clientlix itself
 *   2000-2999  server (2xxx): hosting control panels and servers (Server\Manager adapters)
 *   3000-3999  domain (3xxx): domain registrars (Registrar adapters)
 *
 * Each such error is shown with its four-digit code and a short link to its help page,
 * https://clientlix.medialix.in/e/NNNN. Other codes (none, 9999 "unknown", a database SQLSTATE) get no link.
 */
final class ErrorCodes
{
    public const HELP_BASE = 'https://clientlix.medialix.in/e/';
    public const AREAS = ['core' => [1, 1999], 'server' => [2000, 2999], 'domain' => [3000, 3999]];

    /** core, server or domain; null for a code outside the ranges. */
    public static function area(mixed $code): ?string
    {
        $number = self::number($code);
        if ($number === null) {
            return null;
        }
        foreach (self::AREAS as $area => [$from, $to]) {
            if ($number >= $from && $number <= $to) {
                return $area;
            }
        }

        return null;
    }

    /** The code as shown: four digits (0403, 2001). */
    public static function label(mixed $code): ?string
    {
        return self::area($code) === null ? null : sprintf('%04d', self::number($code));
    }

    /** The help page of a code in the ranges, or null. */
    public static function helpUrl(mixed $code): ?string
    {
        $label = self::label($code);

        return $label === null ? null : self::HELP_BASE . $label;
    }

    private static function number(mixed $code): ?int
    {
        if (is_int($code)) {
            return $code;
        }
        if (is_string($code) && preg_match('/^\d{1,4}$/', $code) === 1) {
            return (int) $code;
        }

        return null;
    }
}
