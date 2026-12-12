<?php

declare(strict_types=1);

namespace Clientlix;

/**
 * Clientlix: thrown by a module's site(string $host) for a host it serves but cannot serve now; the request gets a
 * 503 page instead of the primary site (Site::unavailable()). The core throws it too where a site's stored key or its
 * module's answer (a price: Mod\Product\CurrencyPrices::site()) cannot be had now.
 */
final class SiteUnavailableException extends \RuntimeException
{
}
