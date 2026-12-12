<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Cart\Controller;

class Client implements \Clientlix\InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function register(\Clientlix\App &$app): void
    {
        $app->get('/cart', 'get_cart', [], static::class);
    }

    public function get_cart(\Clientlix\App $app): string
    {
        // Clientlix core patch: /cart renders the theme's cart page (it was an error page).
        return $app->render('mod_cart_index');
    }
}
