<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix;
class Authorization
{
    private $session;

    public function __construct(private \Pimple\Container $di)
    {
        $this->session = $di['session'];
    }

    public function isClientLoggedIn(): bool
    {
        $clientId = $this->session->get('client_id');
        if (!$clientId) {
            return false;
        }

        // Clientlix (Phase 8, #1595): checked once per request; a client page asked it up to 18 times, each loading the client.
        $open = \Clientlix\RequestCache::remember($this->di, 'auth.client_open.' . (int) $clientId, function () use ($clientId): bool {
            $client = $this->di['db']->load('Client', $clientId);

            // Clientlix core patch: Inactive clients sign in as Active ones.
            return $client && in_array($client->status, \Model_Client::OPEN, true);
        });
        if (!$open) {
            $this->session->delete('client_id');

            return false;
        }

        return true;
    }

    public function isAdminLoggedIn(): bool
    {
        $admin = $this->session->get('admin');
        if (!$admin) {
            return false;
        }

        // Clientlix (Phase 8, #1595): checked once per request; an admin page asked it up to ten times, each loading the staff row.
        $active = \Clientlix\RequestCache::remember($this->di, 'auth.admin_active.' . (int) $admin['id'], function () use ($admin): bool {
            $adminModel = $this->di['db']->load('Admin', $admin['id']);

            return $adminModel && $adminModel->status === \Model_Admin::STATUS_ACTIVE && !$adminModel->isCron();
        });
        if (!$active) {
            $this->session->delete('admin');

            return false;
        }

        return true;
    }

    public function authorizeUser(?object $user, string $plainTextPassword): ?object
    {
        if ($user === null) {
            $this->di['password']->dummyVerify($plainTextPassword);

            return null;
        }

        if ($this->di['password']->verify($plainTextPassword, $user->pass)) {
            if ($this->di['password']->needsRehash($user->pass)) {
                $user->pass = $this->di['password']->hashIt($plainTextPassword);
                $user->updated_at = date('Y-m-d H:i:s');
                $this->di['db']->store($user);
            }

            return $user;
        }

        return null;
    }
}
