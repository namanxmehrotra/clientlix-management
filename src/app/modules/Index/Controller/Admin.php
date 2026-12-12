<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Index\Controller;

use Clientlix\InjectionAwareInterface;
use Symfony\Component\HttpFoundation\Response;

class Admin implements InjectionAwareInterface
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
        $app->get('', 'get_index', [], static::class);
        $app->get('/', 'get_index', [], static::class);
        $app->get('/index', 'get_index', [], static::class);
        $app->get('/index/', 'get_index', [], static::class);
    }

    public function get_index(\Clientlix\App $app): string|Response
    {
        if ($this->di['auth']->isAdminLoggedIn()) {
            // Clientlix core patch: setup wizard. A new install opens the setup wizard
            // (Clientlix Setup.php) for a Super Administrator until it is finished or skipped.
            if (\Clientlix\Mod\Clientlix\Setup::pending($this->di) && \Clientlix\Mod\Clientlix\Setup::allowed($this->di)) {
                return $app->redirect('/clientlix/setup');
            }

            return $app->render('mod_index_dashboard');
        }

        // Clientlix core patch: a staff sign-in waiting for its email PIN goes to the PIN page
        // (Clientlix/SignInSecurity.php); the sign-in form returns here.
        if (\Clientlix\Mod\Clientlix\SignInSecurity::pending($this->di, 'staff') !== null) {
            return $app->redirect('/staff/login/pin');
        }
        // Clientlix core patch: one waiting for its authenticator code goes to the code page (Client/TwoFactor.php).
        if (\Clientlix\Mod\Client\TwoFactor::staffPending($this->di) !== null) {
            return $app->redirect('/staff/login/code');
        }

        return $app->redirect('/staff/login');
    }
}
