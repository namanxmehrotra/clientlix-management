<?php

declare(strict_types=1);

namespace Clientlix\Mod\Seo;

/**
 * Clientlix (Phase 7, #64): the tags public pages carry for search engines and link previews: the
 * canonical address (the site address and the page's path, without its query), Open Graph and Twitter
 * card values, and JSON-LD (an Organization on every page, a Product on a product's order page).
 *
 * JSON-LD is encoded here with every character that could close the <script> escaped, so a company or
 * product name cannot break out of the tag.
 */
final class Meta
{
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public static function canonical(string $systemUrl, string $path): string
    {
        $path = '/' . ltrim(preg_replace('#[?\#].*\z#s', '', $path) ?? '', '/');

        return rtrim($systemUrl, '/') . ($path === '/' ? '/' : $path);
    }

    /** @param array{name?: ?string, logo_url?: ?string, www?: ?string} $company */
    public static function organization(array $company, string $siteUrl): string
    {
        $data = ['@context' => 'https://schema.org', '@type' => 'Organization', 'url' => $siteUrl];
        if (trim((string) ($company['name'] ?? '')) !== '') {
            $data['name'] = trim((string) $company['name']);
        }
        if (self::isHttp((string) ($company['logo_url'] ?? ''))) {
            $data['logo'] = (string) $company['logo_url'];
        }

        return (string) json_encode($data, self::JSON_FLAGS);
    }

    /**
     * A product with its offers: one per enabled price, in the currency shown.
     *
     * @param list<array{price: float|int|string, cycle?: string}> $prices
     */
    public static function product(string $name, string $description, string $url, array $prices, string $currency): string
    {
        $offers = [];
        foreach ($prices as $price) {
            $offers[] = array_filter([
                '@type' => 'Offer',
                'price' => number_format((float) $price['price'], 2, '.', ''),
                'priceCurrency' => $currency,
                'availability' => 'https://schema.org/InStock',
                'url' => $url,
                'name' => $price['cycle'] ?? null,
            ], static fn (mixed $value): bool => $value !== null);
        }
        $data = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $name,
            'description' => mb_substr(trim(strip_tags($description)), 0, 500) ?: null,
            'url' => $url,
            'offers' => $offers === [] ? null : (count($offers) === 1 ? $offers[0] : $offers),
        ], static fn (mixed $value): bool => $value !== null);

        return (string) json_encode($data, self::JSON_FLAGS);
    }

    private static function isHttp(string $url): bool
    {
        return preg_match('#\Ahttps?://#i', $url) === 1;
    }
}
