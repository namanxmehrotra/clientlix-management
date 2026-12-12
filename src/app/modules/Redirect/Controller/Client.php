<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Redirect\Controller;

use Clientlix\Http\ResponseFactory;
use Symfony\Component\HttpFoundation\Response;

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
        // Clientlix: the Client controller has no get_profile/get_balance (every visit was a 500);
        // these short addresses now lead to the profile and wallet pages.
        $app->get('/me', 'get_profile', [], static::class);
        $app->get('/balance', 'get_balance', [], static::class);
        $app->get('/reset-password-confirm/:hash', 'get_reset_password_confirm', ['hash' => '[a-z0-9]+'], '\\' . \Clientlix\Mod\Client\Controller\Client::class);
        $app->get('/emails', 'get_emails', [], '\\' . \Clientlix\Mod\Email\Controller\Client::class);
        $app->get('/banklink/:hash/:id', 'get_banklink', ['id' => '[0-9]+', 'hash' => '[a-z0-9]+'], '\\' . \Clientlix\Mod\Invoice\Controller\Client::class);
        // Clientlix: the News aliases only while the News extension is on; without it they would
        // fail on its disabled API (like /news, they then answer 404).
        if ($this->di['mod_service']('extension')->isExtensionActive('mod', 'news')) {
            $app->get('/blog', 'get_news', [], '\\' . \Clientlix\Mod\News\Controller\Client::class);
            $app->get('/blog/:slug', 'get_news_item', ['slug' => '[a-z0-9-]+'], '\\' . \Clientlix\Mod\News\Controller\Client::class);
        }
        $app->get('/service', 'get_orders', [], '\\' . \Clientlix\Mod\Order\Controller\Client::class);
        $app->get('/service/manage/:id', 'get_order', ['id' => '[0-9]+'], '\\' . \Clientlix\Mod\Order\Controller\Client::class);
        $app->get('/contact-us', 'get_contact_us', [], '\\' . \Clientlix\Mod\Support\Controller\Client::class);
        $app->get('/contact-us/conversation/:hash', 'get_ticket_redirect', ['hash' => '[a-z0-9]+'], '\\' . \Clientlix\Mod\Support\Controller\Client::class);

        $service = $this->di['mod_service']('redirect');
        $redirects = $service->getRedirects();
        foreach ($redirects as $redirect) {
            // Clientlix core patch (ext redirect): a switched-off redirect is not routed, so its path works as if it had none.
            if (!$redirect['enabled']) {
                continue;
            }
            $app->get('/' . $redirect['path'], 'do_redirect', [], static::class);
        }
    }

    public function get_profile(\Clientlix\App $app): Response
    {
        return $app->permanentRedirect('client/profile');
    }

    public function get_balance(\Clientlix\App $app): Response
    {
        return $app->permanentRedirect('client/balance');
    }

    public function do_redirect(\Clientlix\App $app): Response
    {
        $service = $this->di['mod_service']('redirect');
        $redirect = $service->getRedirectByPath($app->uri);

        if ($redirect === null || !$this->isTargetAllowed($redirect['target'])) {
            return (new ResponseFactory())->html('', 404);
        }

        // Clientlix core patch (ext redirect): a target without a scheme is a client-area path; sent as typed, the browser resolved it against the old path's folder.
        $target = is_string(parse_url($redirect['target'], PHP_URL_SCHEME)) ? $redirect['target'] : $this->di['url']->link($redirect['target']);

        return $app->redirectUrl($target, $redirect['type']);
    }

    private function isTargetAllowed(string $target): bool
    {
        if (trim($target) === '' || strpbrk($target, "\r\n") !== false) {
            return false;
        }

        $scheme = parse_url($target, PHP_URL_SCHEME);
        if (is_string($scheme) && !in_array(strtolower($scheme), ['http', 'https'], true)) {
            return false;
        }

        return true;
    }
}
