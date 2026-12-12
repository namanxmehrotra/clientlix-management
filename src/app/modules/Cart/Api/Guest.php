<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Cart\Api;

use Clientlix\Mod\Cart\Entity\Cart;
use Clientlix\Mod\Currency\Entity\Currency;
use Clientlix\Mod\Product\Entity\Promo;
use Clientlix\Validation\Api\RequiredParams;

/**
 * Shopping cart management.
 */
class Guest extends \Clientlix\Api\AbstractApi
{
    /**
     * Get the contents of the current shopping cart.
     *
     * @return array Contents of the shopping cart
     */
    public function get()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->toApiArray($cart);
    }

    /**
     * Number of products in the current shopping cart, without creating a cart.
     */
    public function count(): int
    {
        // Clientlix core patch: the header shows the cart count on every page.
        return $this->getService()->countSessionCartItems();
    }

    /**
     * Completely remove shopping cart contents.
     *
     * @return bool
     */
    public function reset()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->resetCart($cart);
    }

    /**
     * Set shopping cart currency.
     *
     * @return bool
     */
    #[RequiredParams(['currency' => 'Currency code was not passed'])]
    public function set_currency($data)
    {
        $currencyService = $this->getDi()['mod_service']('currency');
        /** @var \Clientlix\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->findOneByCode($data['currency']);
        // Clientlix core patch: nor one the site does not offer (Clientlix\Site::visible()).
        if (!$currency instanceof Currency || !\Clientlix\Site::shows($this->getDi(), 'currency', $currency->getCode())) {
            throw new \Clientlix\InformationException('Currency not found');
        }
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->changeCartCurrency($cart, $currency);
    }

    /**
     * Retrieve information about currently selected shopping cart currency.
     *
     * @return array Currency details
     */
    public function get_currency()
    {
        $cart = $this->getService()->getSessionCart();

        $currencyService = $this->getDi()['mod_service']('currency');
        /** @var \Clientlix\Mod\Currency\Repository\CurrencyRepository $currencyRepository */
        $currencyRepository = $currencyService->getCurrencyRepository();
        $currency = $currencyRepository->find($cart instanceof Cart ? $cart->getCurrencyId() : $cart->currency_id);
        if (!$currency instanceof Currency) {
            $currency = $currencyRepository->findDefault();
            if (!$currency instanceof Currency) {
                throw new \Clientlix\Exception('No currency available');
            }
        }

        return $currency->toApiArray();
    }

    /**
     * Apply Promo code to shopping cart.
     *
     * @return bool
     */
    #[RequiredParams(['promocode' => 'Promo code was not passed'])]
    public function apply_promo($data)
    {
        $this->getDi()['rate_limiter']->consumeOrThrow('cart_promo_apply_ip', (string) $this->getIp());

        $promo = $this->getService()->findActivePromoByCode($data['promocode']);
        if (!$promo instanceof Promo) {
            throw new \Clientlix\InformationException('The promo code has expired or does not exist');
        }

        if (!$this->getService()->isPromoAvailableForClientGroup($promo)) {
            throw new \Clientlix\InformationException('Promo code cannot be applied to your account');
        }

        if (!$this->getService()->promoCanBeApplied($promo)) {
            throw new \Clientlix\InformationException('The promo code has expired or does not exist');
        }

        $cart = $this->getService()->getSessionCart();

        return $this->getService()->applyPromo($cart, $promo);
    }

    /**
     * Removes promo from shopping cart and resets discounted prices if any.
     *
     * @return bool
     */
    public function remove_promo()
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->removePromo($cart);
    }

    /**
     * Removes product from shopping cart.
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Cart item ID was not passed'])]
    public function remove_item($data)
    {
        $cart = $this->getService()->getSessionCart();

        return $this->getService()->removeProduct($cart, $data['id'], true);
    }

    /**
     * Add a product to the shopping cart.
     *
     * @param array $data Product data
     *
     * @optional array $addons - selected addons, keyed by addon ID. Each entry accepts `selected` (bool),
     *                           `period` (string, for recurrent addons) and `quantity` (int, only honored
     *                           when the addon allows quantity selection - otherwise it resolves to 1).
     *
     * @return bool
     */
    #[RequiredParams(['id' => 'Product ID was not passed'])]
    public function add_item($data)
    {
        $cart = $this->getService()->getSessionCart();
        $productService = $this->di['mod_service']('product');

        $product = $productService->findOneActiveById((int) $data['id']);
        if (!$product instanceof \Clientlix\Mod\Product\Entity\Product) {
            throw new \Clientlix\InformationException('Product not found');
        }

        if ($product->isAddon()) {
            throw new \Clientlix\InformationException('Addon products cannot be added separately.');
        }

        if (is_array($data['addons'] ?? '')) {
            $productService->validateSelectedAddonsForProduct($product, $data['addons']);
        }

        // Clientlix (Phase 7, #1419): a named price is typed in the cart's currency; the cart line keeps it
        // in the default currency, as every other price (Product/NameYourPrice.php).
        if (\Clientlix\Mod\Product\NameYourPrice::settings($product)['enabled']) {
            $currency = $this->di['mod_service']('currency')->getCurrencyRepository()->find((int) $cart->getCurrencyId());
            $rate = $currency !== null ? (float) $currency->getConversionRate() : 1.0;
            \Clientlix\Mod\Product\NameYourPrice::useCurrency($rate, $currency !== null ? (string) $currency->getCode() : '');
            if (array_key_exists('chosen_price', $data) && $data['chosen_price'] !== '' && $data['chosen_price'] !== null) {
                $data['chosen_price'] = \Clientlix\Mod\Product\NameYourPrice::toDefault($data['chosen_price'], $rate) ?? 'invalid';
            }
        } else {
            unset($data['chosen_price']);
        }

        // reset cart by default
        if (!isset($data['multiple']) || !$data['multiple']) {
            $this->reset();
        }

        return $this->getService()->addItem($cart, $product, $data);
    }

    /**
     * Clientlix (Phase 7, #556): products suggested for what is in the visitor's cart (Cart/Suggestions.php).
     * A visitor without a cart gets none (no cart is made).
     */
    public function suggestions(): array
    {
        if ($this->getService()->countSessionCartItems() === 0) {
            return [];
        }
        $ids = array_map(static fn (array $item): int => (int) ($item['product_id'] ?? 0), $this->get()['items'] ?? []);

        return \Clientlix\Mod\Cart\Suggestions::forProducts($this->getDi(), $ids);
    }
}
