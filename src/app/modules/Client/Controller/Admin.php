<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Client\Controller;

use Symfony\Component\HttpFoundation\Response;

class Admin implements \Clientlix\InjectionAwareInterface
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

    public function fetchNavigation(): array
    {
        return [
            'group' => [
                'index' => 200,
                'location' => 'client',
                'label' => __trans('Clients'),
                'uri' => $this->di['url']->adminLink('client'),
                'class' => 'address-book',
            ],
            'subpages' => [
                [
                    'location' => 'client',
                    'label' => __trans('Overview'),
                    'uri' => $this->di['url']->adminLink('client'),
                    'index' => 100,
                    'class' => '',
                ],
                [
                    'location' => 'activity',
                    'index' => 900,
                    'label' => __trans('Client Login History'),
                    'uri' => $this->di['url']->adminLink('client/logins'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Clientlix\App &$app): void
    {
        $app->get('/client', 'get_index', [], static::class);
        $app->get('/client/', 'get_index', [], static::class);
        $app->get('/client/index', 'get_index', [], static::class);
        $app->get('/client/login/:id', 'get_login', ['id' => '[0-9]+'], static::class);
        $app->get('/client/manage/:id', 'get_manage', ['id' => '[0-9]+'], static::class);
        $app->get('/client/group/:id', 'get_group', ['id' => '[0-9]+'], static::class);
        // Clientlix core patch: no /client/create page (it had no handler: a 500); staff add clients in the New Client dialog.
        $app->get('/client/logins', 'get_history', [], static::class);
        // Clientlix core patch: a client's data as a JSON file (Privacy.php).
        $app->get('/client/privacy-export/:id', 'get_privacy_export', ['id' => '[0-9]+'], static::class);
        // Clientlix core patch: private client documents are streamed only after staff authorization.
        $app->get('/client/file/:id', 'get_file', ['id' => '[0-9]+'], static::class);
        // Clientlix core patch: ID documents are decrypted only for staff who may open the client (IdDocuments.php).
        $app->get('/client/id-document/:id', 'get_id_document', ['id' => '[0-9]+'], static::class);
    }

    public function get_index(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_client_index');
    }

    public function get_manage(\Clientlix\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $client = $api->client_get(['id' => $id]);

        // Clientlix core patch: the privacy tools' buttons (Privacy.php).
        return $app->render('mod_client_manage', ['client' => $client, 'privacy_tools' => \Clientlix\Mod\Client\Privacy::toolsOn($this->di)]);
    }

    public function get_group(\Clientlix\App $app, $id): string
    {
        $api = $this->di['api_admin'];
        $model = $api->client_group_get(['id' => $id]);

        return $app->render('mod_client_group', ['group' => $model]);
    }

    public function get_history(\Clientlix\App $app): string
    {
        $api = $this->di['api_admin'];

        return $app->render('mod_client_login_history');
    }

    public function get_login(\Clientlix\App $app, $id): Response
    {
        // Clientlix core patch: switching client identity requires the session's CSRF token.
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \Clientlix\InformationException('CSRF token invalid', null, 403);
        }
        $api = $this->di['api_admin'];

        $redirect_to = '/';

        $query = $app->getRequest()->query->get('r');
        if ($query) {
            $r = $query;
            $redirect_to = '/' . trim((string) $r, '/');
        }

        // Clientlix core patch: a client of another site host is signed in there with a one-time address (Client\StaffSignIn).
        $elsewhere = $api->client_login_link(['id' => $id, 'path' => $redirect_to]);
        if (is_string($elsewhere)) {
            return $app->redirectUrl($elsewhere, 302);
        }
        $api->client_login(['id' => $id]);

        return $app->redirectUrl($this->di['tools']->url($redirect_to), 301);
    }

    /**
     * Clientlix: a client's data as a JSON file (Privacy::export): the privacy tools on, the
     * "export" permission, and the page's CSRF token in the link (no download from another site).
     */
    public function get_privacy_export(\Clientlix\App $app, $id): Response
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('staff')->checkPermissionsAndThrowException('client', 'export');
        if (!\Clientlix\Mod\Client\Privacy::toolsOn($this->di)) {
            throw new \Clientlix\InformationException('The privacy tools are off (System → Settings → Clients → Privacy).');
        }
        $token = $this->di['request']->query->get('CSRFToken');
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($token) || !is_string($session) || $session === '' || !hash_equals($session, $token)) {
            throw new \Clientlix\InformationException('CSRF token invalid', null, 403);
        }
        // Clientlix core patch: the export has the client's records of every site: only for staff whom no site is closed to.
        if (\Clientlix\Site::staffSites($this->di, 'view') !== null) {
            throw new \Clientlix\InformationException('You cannot work on this site.', [], 403);
        }
        $json = json_encode(\Clientlix\Mod\Client\Privacy::export($this->di, (int) $id, true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $this->di['logger']->setChannel('privacy')->info(sprintf('Data of client #%d exported by staff', (int) $id));

        return new Response((string) $json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="client-' . (int) $id . '-data-' . date('Y-m-d') . '.json"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function get_file(\Clientlix\App $app, $id): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('staff')->checkPermissionsAndThrowException('client', 'view');

        return \Clientlix\Mod\Client\Files::download($this->di, (int) $id);
    }

    public function get_id_document(\Clientlix\App $app, $id): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('staff')->checkPermissionsAndThrowException('client', 'view');

        return \Clientlix\Mod\Client\IdDocuments::download($this->di, (int) $id);
    }
}
