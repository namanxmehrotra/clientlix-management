<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Products management api.
 */

namespace Clientlix\Mod\Product\Api;

use Clientlix\Mod\Product\Entity\Product;

class Guest extends \Clientlix\Api\AbstractApi
{
    /**
     * Get paginated list of products.
     *
     * @return array
     * Clientlix core patch: visibility(product_category) limits store products and groups.
     */
    public function get_list($data)
    {
        $data['status'] = 'enabled';
        // Clientlix core patch: switching off a module leaves its products' status as saved.
        $data['exclude_types'] = \Clientlix\ServiceTypes::switchedOff($this->getDi());
        $data['show_hidden'] = false;
        // Clientlix core patch: only the products this site offers (Clientlix\Site::visible()).
        $data['visible_ids'] = \Clientlix\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \Clientlix\Site::visible($this->getDi(), 'product_category');

        return $this->pricedService()->getPaginatedProducts($data);
    }

    /**
     * Get products pairs. Product id -> title values.
     *
     * @return array
     */
    public function get_pairs($data)
    {
        $data['products_only'] = true;
        $data['active_only'] = true;
        // Clientlix core patch: only what the store shows, as get_list (enabled, not hidden).
        $data['status'] = 'enabled';
        // Clientlix core patch: the store pairs follow the store list's service module availability.
        $data['exclude_types'] = \Clientlix\ServiceTypes::switchedOff($this->getDi());
        $data['show_hidden'] = false;
        // Clientlix core patch: the store pairs follow the site's products as the store list does.
        $data['visible_ids'] = \Clientlix\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \Clientlix\Site::visible($this->getDi(), 'product_category');
        $service = $this->getService();

        return $service->getPairs($data);
    }

    /**
     * Get product by ID.
     *
     * @return array
     *
     * @throws \Clientlix\Exception
     */
    public function get($data)
    {
        if (!isset($data['id']) && !isset($data['slug'])) {
            throw new \Clientlix\Exception('Product ID or slug is missing');
        }

        $id = $data['id'] ?? null;
        $slug = $data['slug'] ?? null;

        $service = $this->pricedService();
        if ($id) {
            $model = $service->findOneActiveById((int) $id);
        } else {
            $model = $service->findOneActiveBySlug($slug);
        }

        if (!$model instanceof Product) {
            // Clientlix core patch: 404, so a missing product page is "not found" rather than a server error.
            throw new \Clientlix\InformationException('Product not found', null, 404);
        }

        return $service->toApiArray($model);
    }

    /**
     * Get paginated list of product categories.
     *
     * @return array
     */
    public function category_get_list($data)
    {
        $data['status'] = 'enabled';
        // Clientlix core patch: only the categories with a product this site offers (Clientlix\Site::visible()).
        $data['visible_ids'] = \Clientlix\Site::visible($this->getDi(), 'product');
        $data['visible_category_ids'] = \Clientlix\Site::visible($this->getDi(), 'product_category');

        return $this->pricedService()->getPaginatedProductCategories($data);
    }

    /**
     * Get pairs of product categories.
     *
     * @return array
     */
    public function category_get_pairs($data)
    {
        $pairs = $this->getService()->getProductCategoryPairs($data);
        $visible = \Clientlix\Site::visible($this->getDi(), 'product_category');

        return $visible === null ? $pairs : array_intersect_key($pairs, array_flip($visible));
    }

    /**
     * Clientlix core patch: fixed currency prices (Product/CurrencyPrices.php). The product service
     * with prices in the visitor's currency (the cart's): the store multiplies them by its rate.
     */
    private function pricedService(): \Clientlix\Mod\Product\Service
    {
        return $this->getService()->inCurrency($this->visitorCurrency());
    }

    /** Clientlix: the visitor's currency (the cart's), null for the default one. */
    private function visitorCurrency(): ?string
    {
        try {
            $cart = $this->getDi()['mod_service']('cart');
        } catch (\Throwable) {
            $cart = null;
        }

        // Clientlix core patch: a failed site currency choice must reach the catalogue caller.
        return $cart instanceof \Clientlix\Mod\Cart\Service ? $cart->sessionCurrencyCode() : null;
    }

    /**
     * Clientlix core patch: configurable options (Product/Options.php). The options an active product
     * offers on the order form, with their values and prices in the default currency (keys per
     * Options::PRICE_KEYS; a site's own prices as their equivalents). `product_id`.
     */
    public function options($data): array
    {
        $model = $this->getService()->findOneActiveById((int) ($data['product_id'] ?? 0));
        if (!$model instanceof Product) {
            throw new \Clientlix\InformationException('Product not found');
        }

        // Clientlix core patch: the site's own option prices, in the visitor's currency as the cart bills them.
        return \Clientlix\Mod\Product\Options::forProduct($this->getDi(), (int) $model->getId(), currency: $this->visitorCurrency());
    }

    /**
     * Clientlix (Phase 7, #1037): whether the store shows how much longer billing cycles save.
     */
    public function show_savings(): bool
    {
        return \Clientlix\Mod\Product\Savings::shown($this->getDi());
    }
}
