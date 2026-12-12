<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Seo;

use Clientlix\InjectionAwareInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

class Service implements InjectionAwareInterface
{
    public const INDEXNOW_URL = 'https://api.indexnow.org/indexnow';

    /**
     * Clientlix (Phase 7, #64): the IndexNow endpoints, each with its own last submit. IndexNow engines
     * share what they receive, so the hub alone reaches them all; a site may also ping engines directly.
     * Google takes no pings (its sitemap ping ended in 2023): Search Console reads the sitemap.
     */
    public const ENGINES = [
        'indexnow' => ['name' => 'IndexNow', 'url' => self::INDEXNOW_URL],
        'bing' => ['name' => 'Bing', 'url' => 'https://www.bing.com/indexnow'],
        'yandex' => ['name' => 'Yandex', 'url' => 'https://yandex.com/indexnow'],
        'seznam' => ['name' => 'Seznam', 'url' => 'https://search.seznam.cz/indexnow'],
        'naver' => ['name' => 'Naver', 'url' => 'https://searchadvisor.naver.com/indexnow'],
    ];

    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getModulePermissions(): array
    {
        return [
            'view' => [
                'type' => 'bool',
                'display_name' => __trans('View SEO information'),
                'description' => __trans('Allows the staff member to view SEO status.'),
            ],
            'manage' => [
                'type' => 'bool',
                'display_name' => __trans('Manage SEO'),
                'description' => __trans('Allows the staff member to submit the sitemap to search engines.'),
            ],
            'manage_settings' => [],
        ];
    }

    public function install(): void
    {
        $this->saveConfig([]);
    }

    public function getInfo(): array
    {
        $config = $this->di['mod_config']('seo');
        $key = $config['indexnow_key'] ?? null;
        $enabled = self::enabledEngines($config);
        $engines = [];
        foreach (self::ENGINES as $code => $engine) {
            $engines[$code] = ['name' => $engine['name'], 'enabled' => in_array($code, $enabled, true), 'last' => $this->getLastSubmit($code)];
        }

        return [
            'sitemap_url' => SYSTEM_URL . 'sitemap.xml',
            'key' => $key,
            'key_url' => $key !== null ? SYSTEM_URL . $key . '.txt' : null,
            'last_submit' => $this->getLastSubmit(),
            'auto_submit' => self::autoSubmit($config, $this->di),
            'engines' => $engines,
            'google_verification' => $config['google_verification'] ?? '',
            'bing_verification' => $config['bing_verification'] ?? '',
        ];
    }

    /**
     * Clientlix (Phase 7, #64): cron submits unless turned off: the SEO Tools switch, else the installer's
     * answer (setting seo_auto_submit), else on.
     */
    public static function autoSubmit(array $config, ?\Pimple\Container $di = null): bool
    {
        if (isset($config['auto_submit'])) {
            return (string) $config['auto_submit'] !== '0';
        }
        try {
            return $di === null || (string) $di['mod_service']('system')->getParamValue('seo_auto_submit', '1') !== '0';
        } catch (\Throwable) {
            return true;
        }
    }

    /** @return list<string> the engines cron submits to (the IndexNow hub when none are set) */
    public static function enabledEngines(array $config): array
    {
        $engines = array_values(array_intersect(array_keys(self::ENGINES), (array) ($config['engines'] ?? ['indexnow'])));

        return $engines === [] ? ['indexnow'] : $engines;
    }

    public function getVerification(): array
    {
        $config = $this->di['mod_config']('seo');

        return ['google' => $config['google_verification'] ?? '', 'bing' => $config['bing_verification'] ?? ''];
    }

    public function saveVerification(array $data): void
    {
        $changes = [];
        // Clientlix (Phase 7, #64): the automatic submits and the engines they go to.
        if (array_key_exists('auto_submit', $data)) {
            $changes['auto_submit'] = filter_var($data['auto_submit'], FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
        }
        if (array_key_exists('engines', $data)) {
            $engines = is_array($data['engines']) ? $data['engines'] : explode(',', (string) $data['engines']);
            $changes['engines'] = array_values(array_intersect(array_keys(self::ENGINES), array_map('strval', $engines))) ?: ['indexnow'];
        }
        $codes = [];
        foreach (['google_verification', 'bing_verification'] as $name) {
            $code = $data[$name] ?? '';
            if (!is_string($code) || preg_match('/\A[A-Za-z0-9_-]{0,100}\z/', $code = trim($code)) !== 1) {
                throw new \Clientlix\InformationException('Enter only the code: letters, digits, - and _.');
            }
            $codes[$name] = $code;
        }
        $this->saveConfig([...$codes, ...$changes]);
    }

    /**
     * Submits the sitemap's addresses to IndexNow when the sitemap changed since the last
     * successful submit (always when forced).
     *
     * @return array|null the result, or null when nothing was submitted
     */
    public function submit(bool $forced = false, string $engine = 'indexnow'): ?array
    {
        if (!isset(self::ENGINES[$engine])) {
            throw new \Clientlix\InformationException('Unknown search engine.');
        }
        $key = $this->di['mod_config']('seo')['indexnow_key'] ?? null;
        $last = $this->getLastSubmit($engine);
        // Clientlix core patch (ext seo): a failed submit is retried after a day, not on every cron run.
        if ($key === null || (!$forced && $last !== null && !$last['ok'] && time() - strtotime((string) $last['at']) < 86400)) {
            return null;
        }

        $http = $this->di['http_client'];
        $result = ['at' => date('Y-m-d H:i:s'), 'ok' => false, 'status' => 0, 'count' => 0, 'error' => '', 'hash' => '', 'engine' => $engine];
        try {
            $sitemap = $this->sitemap ??= $http->request('GET', SYSTEM_URL . 'sitemap.xml', ['timeout' => 10])->getContent();
            $result['hash'] = hash('sha256', $sitemap);
            if (!$forced && $last !== null && $last['ok'] && $last['hash'] === $result['hash']) {
                return null;
            }

            preg_match_all('#<loc>\s*(.*?)\s*</loc>#s', $sitemap, $matches);
            $urls = array_slice(array_values(array_unique(array_map(fn (string $url): string => html_entity_decode($url, ENT_QUOTES | ENT_XML1), $matches[1]))), 0, 10000);
            $result['count'] = count($urls);
            if ($urls === []) {
                $result['error'] = 'The sitemap lists no pages.';
            } else {
                $result['status'] = $http->request('POST', self::ENGINES[$engine]['url'], [
                    'timeout' => 10,
                    'json' => [
                        'host' => parse_url(SYSTEM_URL, PHP_URL_HOST),
                        'key' => $key,
                        'keyLocation' => SYSTEM_URL . $key . '.txt',
                        'urlList' => $urls,
                    ],
                ])->getStatusCode();
                $result['ok'] = in_array($result['status'], [200, 202], true);
            }
        } catch (ExceptionInterface $e) {
            $result['error'] = $e->getMessage();
        }

        if (!$result['ok']) {
            error_log('IndexNow submit to ' . self::ENGINES[$engine]['name'] . ' failed: ' . ($result['error'] ?: 'HTTP ' . $result['status']));
        }
        if ($engine === 'indexnow') {
            unset($result['engine']); // the hub's result keeps its original shape
        }
        $this->di['mod_service']('system')->setParamValue(self::param($engine), json_encode($result));

        return $result;
    }

    /** The sitemap of this run, fetched once for every engine. */
    private ?string $sitemap = null;

    public function getLastSubmit(string $engine = 'indexnow'): ?array
    {
        $saved = json_decode((string) $this->di['mod_service']('system')->getParamValue(self::param($engine), ''), true);

        return is_array($saved) ? $saved : null;
    }

    private static function param(string $engine): string
    {
        return $engine === 'indexnow' ? 'mod_seo_indexnow' : 'mod_seo_indexnow_' . $engine;
    }

    private function saveConfig(array $changes): void
    {
        $extension = $this->di['mod_service']('extension');
        $config = [...$extension->getConfig('mod_seo'), ...$changes];
        $config['indexnow_key'] ??= bin2hex(random_bytes(16));
        $extension->setConfig($config);
    }

    public static function onBeforeAdminCronRun(\Clientlix\Event $event): bool
    {
        try {
            $di = $event->getDi();
            $config = $di['mod_config']('seo');
            // Clientlix (Phase 7, #64): only while automatic submits are on, to each engine chosen.
            if (self::autoSubmit($config, $di)) {
                $service = $di['mod_service']('seo');
                foreach (self::enabledEngines($config) as $engine) {
                    $service->submit(false, $engine);
                }
            }
        } catch (\Exception $e) {
            error_log($e->getMessage());
        }

        return true;
    }
}
