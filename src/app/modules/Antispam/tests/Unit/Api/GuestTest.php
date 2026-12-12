<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use function Tests\Helpers\container;

dataset('recaptcha config', fn (): array => [
    [
        [
            'captcha_recaptcha_publickey' => 1234,
            'captcha_enabled' => true,
        ],
        [
            'publickey' => 1234,
            'enabled' => true,
            'version' => null,
            'captcha_provider' => 'recaptcha_v2',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => null,
            'hcaptcha_site_key' => null,
        ],
    ],
    [
        [
            'captcha_enabled' => true,
        ],
        [
            'publickey' => null,
            'enabled' => true,
            'version' => null,
            'captcha_provider' => 'recaptcha_v2',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => null,
            'hcaptcha_site_key' => null,
        ],
    ],
    [
        [
            'captcha_recaptcha_publickey' => 1234,
            'captcha_enabled' => false,
            'captcha_version' => 2,
        ],
        [
            'publickey' => 1234,
            'enabled' => false,
            'version' => 2,
            'captcha_provider' => 'recaptcha_v2',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => null,
            'hcaptcha_site_key' => null,
        ],
    ],
    [
        [
            'captcha_enabled' => false,
        ],
        [
            'publickey' => null,
            'enabled' => false,
            'version' => null,
            'captcha_provider' => 'recaptcha_v2',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => null,
            'hcaptcha_site_key' => null,
        ],
    ],
    [
        [
            'captcha_enabled' => true,
            'captcha_provider' => 'turnstile',
            'turnstile_site_key' => 'abc',
        ],
        [
            'publickey' => null,
            'enabled' => true,
            'version' => null,
            'captcha_provider' => 'turnstile',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => 'abc',
            'hcaptcha_site_key' => null,
        ],
    ],
    [
        [
            'captcha_enabled' => true,
            'captcha_provider' => 'hcaptcha',
            'hcaptcha_site_key' => 'abc',
        ],
        [
            'publickey' => null,
            'enabled' => true,
            'version' => null,
            'captcha_provider' => 'hcaptcha',
            'recaptcha_v3_threshold' => 0.5,
            'turnstile_site_key' => null,
            'hcaptcha_site_key' => 'abc',
        ],
    ],
]);

test('dependency injection', function (): void {
    $api = apiEndpoint(new Clientlix\Mod\Antispam\Api\Guest());
    $di = container();
    $api->setDi($di);
    $getDi = $api->getDi();
    expect($getDi)->toEqual($di);
});

test('recaptcha', function (array $config, array $expected): void {
    $api = apiEndpoint(new Clientlix\Mod\Antispam\Api\Guest());
    $di = container();
    $di['mod_config'] = $di->protect(fn (): array => $config);

    $api->setDi($di);
    $result = $api->recaptcha([]);

    expect($result)->toEqual($expected);
})->with('recaptcha config');


test('CAPTCHA widget and verification use the exact request site and reject invalid overrides', function (string $mode): void {
    $di = container();
    $di['site'] = new Clientlix\Site('https://alias.shop.test/', 'alias.shop.test', 'shop/brand');
    $di['site_within'] = new Clientlix\Site('https://records.shop.test/', 'records.shop.test', 'shop/records');
    $di['request_cache'] = new ArrayObject(['site.providers' => ['shop']]);
    $di['mod'] = $di->protect(fn (): object => Mockery::mock(['cannotRun' => null]));
    $di['mod_config'] = $di->protect(fn (): array => [
        'captcha_enabled' => true, 'captcha_provider' => 'turnstile',
        'turnstile_site_key' => 'core-public', 'turnstile_secret_key' => 'core-secret',
    ]);
    $siteModule = new class($mode) {
        public function __construct(private readonly string $mode)
        {
        }

        public function captchaConfig(Clientlix\Site $site): ?array
        {
            expect($site->host)->toBe('alias.shop.test');
            if ($this->mode === 'unavailable') {
                throw new Clientlix\SiteUnavailableException('Test site unavailable');
            }

            return match ($this->mode) {
                'invalid' => ['provider' => 'turnstile', 'public_key' => 'brand-public'],
                'inherit' => null,
                default => ['provider' => 'turnstile', 'public_key' => 'brand-public', 'secret_key' => 'brand-secret'],
            };
        }
    };
    $di['mod_service'] = $di->protect(fn (): object => $siteModule);
    $http = new Symfony\Component\HttpClient\MockHttpClient(function (string $method, string $url, array $options) use ($mode): Symfony\Component\HttpClient\Response\MockResponse {
        parse_str($options['body'], $body);
        expect($method)->toBe('POST')
            ->and($url)->toBe('https://challenges.cloudflare.com/turnstile/v0/siteverify')
            ->and($body['secret'])->toBe($mode === 'inherit' ? 'core-secret' : 'brand-secret');

        return new Symfony\Component\HttpClient\Response\MockResponse('{"success":true}');
    });
    $di['http_client'] = $http;
    $guest = new Clientlix\Mod\Antispam\Api\Guest();
    $guest->setDi($di);
    $service = new Clientlix\Mod\Antispam\Service();
    $service->setDi($di);
    $check = fn () => $service->checkCaptcha(['cf-turnstile-response' => 'response']);

    if ($mode === 'invalid' || $mode === 'unavailable') {
        $exception = $mode === 'invalid' ? Clientlix\InformationException::class : Clientlix\SiteUnavailableException::class;
        expect(fn () => $guest->recaptcha([]))->toThrow($exception)
            ->and($check)->toThrow($exception)
            ->and($http->getRequestsCount())->toBe(0);

        return;
    }
    $widget = $guest->recaptcha([]);
    expect($widget)->toBe([
        'publickey' => null, 'enabled' => true, 'version' => null, 'captcha_provider' => 'turnstile',
        'recaptcha_v3_threshold' => 0.5, 'turnstile_site_key' => $mode === 'inherit' ? 'core-public' : 'brand-public',
        'hcaptcha_site_key' => null,
    ]);
    $check();
    expect($http->getRequestsCount())->toBe(1);
})->with(['override', 'inherit', 'invalid', 'unavailable']);
