<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Security\Controller;

use Clientlix\PaginationOptions;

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
                'index' => 650,
                'location' => 'security',
                'label' => __trans('Security'),
                'class' => 'lock',
            ],
            'subpages' => [
                [
                    'location' => 'security',
                    'label' => __trans('Security Dashboard'),
                    'index' => 100,
                    'uri' => $this->di['url']->adminLink('security'),
                    'class' => '',
                ],
                [
                    'location' => 'security',
                    'label' => __trans('IP Lookup'),
                    'index' => 200,
                    'uri' => $this->di['url']->adminLink('security/iplookup'),
                    'class' => '',
                ],
                [
                    'location' => 'security',
                    'label' => __trans('Rate Limits'),
                    'index' => 300,
                    'uri' => $this->di['url']->adminLink('security/rate-limits'),
                    'class' => '',
                ],
                // Clientlix: Security > Audit log (Clientlix/AuditLog.php), Super Administrators only.
                [
                    'location' => 'security',
                    'label' => __trans('Audit log'),
                    'index' => 350,
                    'uri' => $this->di['url']->adminLink('security/audit'),
                    'class' => '',
                ],
                // Clientlix core patch: Security > Settings, the security settings in one place (mod_security_settings).
                [
                    'location' => 'security',
                    'label' => __trans('Settings'),
                    'index' => 400,
                    'uri' => $this->di['url']->adminLink('extension/settings/security'),
                    'class' => '',
                ],
            ],
        ];
    }

    public function register(\Clientlix\App &$app): void
    {
        $app->get('/security', 'get_index', [], static::class);
        $app->get('/security/', 'get_index', [], static::class);
        $app->get('/security/iplookup', 'ip_lookup', [], static::class);
        $app->get('/security/rate-limits', 'rate_limits', [], static::class);
        $app->get('/security/audit', 'get_audit', [], static::class);
        $app->get('/security/audit/export', 'get_audit_export', [], static::class);
    }

    /** Clientlix: Security > Audit log (Clientlix/AuditLog.php). Super Administrators only. */
    public function get_audit(\Clientlix\App $app): string
    {
        $this->requireSuperAdmin();
        $query = $app->getRequest()->query->all();
        $filters = array_intersect_key($query, array_flip(['event', 'area', 'q', 'from', 'to', 'actor_type', 'actor_id', 'subject_type', 'subject_id']));
        $filters = array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', $filters);
        $log = \Clientlix\Mod\Clientlix\AuditLog::page($this->di, $filters, (int) ($query['page'] ?? 1), (int) ($query['per_page'] ?? \Clientlix\Mod\Clientlix\AuditLog::PER_PAGE));

        return $app->render('mod_security_audit', [
            'log' => $log,
            'verified' => ($query['verify'] ?? '') === '1' ? \Clientlix\Mod\Clientlix\AuditLog::verify($this->di) : null,
            'filters' => $filters,
            'events' => \Clientlix\Mod\Clientlix\AuditLog::EVENTS,
            'days' => \Clientlix\Mod\Clientlix\AuditLog::days(),
        ]);
    }

    /** Clientlix: the audit log of the page's filters as CSV. The link carries the CSRF token. */
    public function get_audit_export(\Clientlix\App $app): \Symfony\Component\HttpFoundation\Response
    {
        $this->requireSuperAdmin();
        $query = $app->getRequest()->query->all();
        $session = $this->di['session']->get('csrf_token');
        if (!is_string($query['CSRFToken'] ?? null) || !is_string($session) || $session === '' || !hash_equals($session, $query['CSRFToken'])) {
            throw new \Clientlix\InformationException('CSRF token invalid', null, 403);
        }
        $filters = array_map(static fn ($value): string => is_scalar($value) ? (string) $value : '', array_intersect_key($query, array_flip(['event', 'area', 'q', 'from', 'to', 'actor_type', 'actor_id', 'subject_type', 'subject_id'])));
        $csv = \Clientlix\Mod\Clientlix\AuditLog::csv($this->di, $filters);
        \Clientlix\Mod\Clientlix\AuditLog::write($this->di, 'audit.exported', ['details' => array_filter($filters)]);

        return new \Symfony\Component\HttpFoundation\Response($csv, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="audit-log-' . date('Y-m-d') . '.csv"',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function requireSuperAdmin(): void
    {
        $this->di['is_admin_logged'];
        $admin = $this->di['session']->get('admin');
        if (!is_array($admin) || !$this->di['mod_service']('staff')->isSuperAdministrator((int) ($admin['id'] ?? 0))) {
            throw new \Clientlix\InformationException('Only Super Administrators can read the audit log.', null, 403);
        }
    }

    public function get_index(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];

        return $app->render('mod_security_index');
    }

    public function ip_lookup(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];
        $record = [];

        $ip = $app->getRequest()->query->get('ip');
        if ($ip !== null && filter_var($ip, FILTER_VALIDATE_IP)) {
            try {
                $record = $this->di['api_admin']->Security_IP_Lookup(['ip' => $ip]);
            } catch (\Exception) {
            }
        }

        return $app->render('mod_security_iplookup', ['record' => $record]);
    }

    public function rate_limits(\Clientlix\App $app): string
    {
        $this->di['is_admin_logged'];
        $this->di['mod_service']('Staff')->checkPermissionsAndThrowException('security', 'view');

        $request = $app->getRequest();
        $ip = $request->query->get('ip');
        $invalidIp = false;
        if (is_string($ip) && $ip !== '' && !filter_var($ip, FILTER_VALIDATE_IP)) {
            $invalidIp = true;
            $ip = null;
        }

        $search = $request->query->get('search');
        $counters = $invalidIp ? [] : $this->di['mod_service']('Security')->getRateLimitList(
            is_string($ip) && $ip !== '' ? $ip : null,
            is_string($search) && $search !== '' ? $search : null,
        );

        $page = filter_var($request->query->get('page', 1), FILTER_VALIDATE_INT, ['options' => ['default' => 1, 'min_range' => 1]]);
        $perPage = filter_var($request->query->get('per_page', 25), FILTER_VALIDATE_INT, ['options' => ['default' => 25, 'min_range' => 1, 'max_range' => 100]]);
        $counters = $this->di['pager']->paginateArray($counters, new PaginationOptions($page, $perPage));

        return $app->render('mod_security_rate_limits', [
            'rate_limit_status' => $this->di['mod_service']('Security')->getRateLimitStatus(),
            'rate_limit_counters' => $counters,
            'rate_limit_invalid_ip' => $invalidIp,
        ]);
    }
}
