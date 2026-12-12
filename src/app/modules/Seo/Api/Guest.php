<?php

declare(strict_types=1);

namespace Clientlix\Mod\Seo\Api;

class Guest extends \Clientlix\Api\AbstractApi
{
    /**
     * The Google Search Console and Bing Webmaster verification codes for the client area head.
     */
    public function verification(): array
    {
        return $this->getService()->getVerification();
    }

    /**
     * Clientlix (Phase 7, #64): the page's canonical address and the site's Organization JSON-LD (Meta.php).
     */
    public function meta(): array
    {
        $company = $this->di['mod_service']('system')->getCompany();
        $site = rtrim(SYSTEM_URL, '/') . '/';

        return [
            'canonical' => \Clientlix\Mod\Seo\Meta::canonical(SYSTEM_URL, (string) $this->di['request']->getPathInfo()),
            'site_name' => (string) ($company['name'] ?? ''),
            'image' => (string) ($company['logo_url'] ?? ''),
            'organization' => \Clientlix\Mod\Seo\Meta::organization($company, $site),
        ];
    }

    /**
     * Clientlix (Phase 7, #64): a product's JSON-LD for its order page.
     *
     * @param array $data name, description, url, currency, prices: list of {price, cycle}
     */
    public function product_jsonld($data): string
    {
        $prices = array_values(array_filter((array) ($data['prices'] ?? []), 'is_array'));

        return \Clientlix\Mod\Seo\Meta::product((string) ($data['name'] ?? ''), (string) ($data['description'] ?? ''), (string) ($data['url'] ?? ''), $prices, (string) ($data['currency'] ?? ''));
    }
}
