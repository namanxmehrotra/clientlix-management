<?php

declare(strict_types=1);

namespace Clientlix\Mod\Custompages;

/**
 * Clientlix (Phase 7, #396): staff's own links in the client area's side menu and top bar, kept as JSON
 * in the system setting custompages_menu_links (the Custom Pages "manage" permission guards it), a list of:
 *
 *   label    the text shown (1-60 characters)
 *   url      a path of this site (/page/about, /order) or an http(s) address
 *   place    side (the side menu) or top (the top bar)
 *   audience all, guests (signed out) or clients (signed in)
 *   new_tab  open in a new tab
 *
 * The list is shown in its saved order. Addresses that could run script (javascript:, data:, //host)
 * are refused when saved and never shown.
 */
final class MenuLinks
{
    public const KEY = 'custompages_menu_links';
    public const MAX = 30;
    public const PLACES = ['side', 'top'];
    public const AUDIENCES = ['all', 'guests', 'clients'];

    /** @return list<array{label: string, url: string, place: string, audience: string, new_tab: bool}> */
    public static function all(\Pimple\Container $di): array
    {
        try {
            $stored = $di['mod_service']('system')->getParamValue(self::KEY, '[]');
        } catch (\Throwable) {
            return [];
        }
        if (is_string($stored)) {
            $stored = json_decode($stored, true);
        }
        $links = [];
        foreach (is_array($stored) ? $stored : [] as $row) {
            try {
                $links[] = self::clean(is_array($row) ? $row : []);
            } catch (\Clientlix\InformationException) {
                // A link edited by hand into something unsafe is left out.
            }
        }

        return array_slice($links, 0, self::MAX);
    }

    /**
     * The links of a place for a visitor, with each address ready for an href.
     *
     * @return list<array{label: string, url: string, place: string, audience: string, new_tab: bool, external: bool}>
     */
    public static function forViewer(\Pimple\Container $di, string $place, bool $signedIn): array
    {
        $result = [];
        foreach (self::all($di) as $link) {
            if ($link['place'] !== $place || ($link['audience'] === 'guests' && $signedIn) || ($link['audience'] === 'clients' && !$signedIn)) {
                continue;
            }
            $external = self::isExternal($link['url']);
            $link['external'] = $external;
            if (!$external) {
                $link['url'] = rtrim(SYSTEM_URL, '/') . $link['url'];
            }
            $result[] = $link;
        }

        return $result;
    }

    /**
     * Checks and saves the whole list.
     *
     * @throws \Clientlix\InformationException
     */
    public static function save(\Pimple\Container $di, array $rows): array
    {
        if (count($rows) > self::MAX) {
            throw new \Clientlix\InformationException('A menu can have at most :max links.', [':max' => self::MAX]);
        }
        $links = [];
        foreach (array_values($rows) as $i => $row) {
            if (!is_array($row) || (trim((string) ($row['label'] ?? '')) === '' && trim((string) ($row['url'] ?? '')) === '')) {
                continue; // an empty row of the form
            }
            try {
                $links[] = self::clean($row);
            } catch (\Clientlix\InformationException $e) {
                throw new \Clientlix\InformationException('Link :n: :reason', [':n' => $i + 1, ':reason' => $e->getMessage()]);
            }
        }
        $di['mod_service']('system')->setParamValue(self::KEY, (string) json_encode($links, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $links;
    }

    /** @return array{label: string, url: string, place: string, audience: string, new_tab: bool} */
    public static function clean(array $row): array
    {
        $label = trim(preg_replace('/\s+/u', ' ', strip_tags((string) ($row['label'] ?? ''))) ?? '');
        if ($label === '' || mb_strlen($label) > 60) {
            throw new \Clientlix\InformationException('Give the link a label of up to 60 characters.');
        }
        $url = self::cleanUrl((string) ($row['url'] ?? ''));
        $place = in_array($row['place'] ?? 'side', self::PLACES, true) ? (string) ($row['place'] ?? 'side') : 'side';
        $audience = in_array($row['audience'] ?? 'all', self::AUDIENCES, true) ? (string) ($row['audience'] ?? 'all') : 'all';

        return [
            'label' => $label,
            'url' => $url,
            'place' => $place,
            'audience' => $audience,
            'new_tab' => filter_var($row['new_tab'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** A site path (/...) or an http(s) address; anything else is refused. */
    public static function cleanUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500 || preg_match('/[\x00-\x20\x7f"<>\\\\]/', $url) === 1) {
            throw new \Clientlix\InformationException('Enter a page of this site (starting with /) or an https:// address.');
        }
        if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
            return $url;
        }
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = parse_url($url, PHP_URL_HOST);
        if (!in_array($scheme, ['http', 'https'], true) || !is_string($host) || $host === '') {
            throw new \Clientlix\InformationException('Enter a page of this site (starting with /) or an https:// address.');
        }

        return $url;
    }

    public static function isExternal(string $url): bool
    {
        return !str_starts_with($url, '/');
    }
}
