<?php

/**
 * Copyright 2022-2026 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

declare(strict_types=1);

use Clientlix\Mod\Client\Controller\Admin;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

use function Tests\Helpers\container;

test('register configures routes', function (): void {
    $controller = new Admin();
    $boxAppMock = Mockery::mock('Clientlix\App');
    $boxAppMock->shouldReceive('get')->atLeast()->once();

    $controller->register($boxAppMock);
});

test('get login redirects to default url when r parameter is absent', function (): void {
    $controller = new Admin();
    $di = container();
    $di['request'] = Request::create('/client/login/5?CSRFToken=current-token');
    $di['session']->shouldReceive('get')->with('csrf_token')->andReturn('current-token');

    $apiAdmin = Mockery::mock();
    // Clientlix\Mod\Client\StaffSignIn: no other site host to sign in on.
    $apiAdmin->shouldReceive('client_login_link')->once()->andReturn(null);
    $apiAdmin->shouldReceive('client_login')->once()->with(['id' => '5'])->andReturn(true);
    $di['api_admin'] = $apiAdmin;

    $controller->setDi($di);

    $capturedUrl = null;
    $boxAppMock = Mockery::mock('Clientlix\App');
    $boxAppMock->shouldReceive('getRequest')->once()->andReturn(Request::create('/client/login/5'));
    $boxAppMock->shouldReceive('redirectUrl')
        ->once()
        ->andReturnUsing(function (string $url, int $status) use (&$capturedUrl): RedirectResponse {
            $capturedUrl = $url;

            return new RedirectResponse($url, $status);
        });

    $response = $controller->get_login($boxAppMock, '5');

    expect($capturedUrl)->toBe(rtrim(SYSTEM_URL, '/') . '/')
        ->and($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getStatusCode())->toBe(301);
});

test('get login redirects to r target when r parameter is present', function (): void {
    $controller = new Admin();
    $di = container();
    $di['request'] = Request::create('/client/login/5?CSRFToken=current-token');
    $di['session']->shouldReceive('get')->with('csrf_token')->andReturn('current-token');

    $apiAdmin = Mockery::mock();
    // Clientlix\Mod\Client\StaffSignIn: no other site host to sign in on.
    $apiAdmin->shouldReceive('client_login_link')->once()->andReturn(null);
    $apiAdmin->shouldReceive('client_login')->once()->with(['id' => '5'])->andReturn(true);
    $di['api_admin'] = $apiAdmin;

    $controller->setDi($di);

    $capturedUrl = null;
    $boxAppMock = Mockery::mock('Clientlix\App');
    $boxAppMock->shouldReceive('getRequest')->once()->andReturn(Request::create('/client/login/5?r=/client/manage/5'));
    $boxAppMock->shouldReceive('redirectUrl')
        ->once()
        ->andReturnUsing(function (string $url, int $status) use (&$capturedUrl): RedirectResponse {
            $capturedUrl = $url;

            return new RedirectResponse($url, $status);
        });

    $response = $controller->get_login($boxAppMock, '5');

    expect($capturedUrl)->toEndWith('/client/manage/5')
        ->and($response)->toBeInstanceOf(RedirectResponse::class)
        ->and($response->getStatusCode())->toBe(301);
});

test('get login sends staff to the one-time address on the client\'s site host without signing in here', function (): void {
    $controller = new Admin();
    $di = container();
    $di['request'] = Request::create('/client/login/5?CSRFToken=current-token');
    $di['session']->shouldReceive('get')->with('csrf_token')->andReturn('current-token');
    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldReceive('client_login_link')->once()->with(['id' => '5', 'path' => '/invoice'])->andReturn('https://b.example.test/staff-sign-in/' . str_repeat('a', 64));
    $apiAdmin->shouldNotReceive('client_login');
    $di['api_admin'] = $apiAdmin;
    $controller->setDi($di);
    $boxAppMock = Mockery::mock('Clientlix\App');
    $boxAppMock->shouldReceive('getRequest')->once()->andReturn(Request::create('/client/login/5?r=invoice'));
    $boxAppMock->shouldReceive('redirectUrl')->once()->andReturnUsing(fn (string $url, int $status): RedirectResponse => new RedirectResponse($url, $status));

    $response = $controller->get_login($boxAppMock, '5');

    // Not 301: a browser keeps a permanent redirect, and the address works once.
    expect($response->getTargetUrl())->toBe('https://b.example.test/staff-sign-in/' . str_repeat('a', 64))
        ->and($response->getStatusCode())->toBe(302);
});

test('get login rejects missing or mismatched CSRF tokens before signing in', function (?string $token): void {
    $controller = new Admin();
    $di = container();
    $di['request'] = Request::create('/client/login/5', 'GET', $token === null ? [] : ['CSRFToken' => $token]);
    $di['session']->shouldReceive('get')->with('csrf_token')->andReturn('current-token');
    $apiAdmin = Mockery::mock();
    $apiAdmin->shouldNotReceive('client_login');
    $di['api_admin'] = $apiAdmin;
    $controller->setDi($di);

    expect(fn () => $controller->get_login(Mockery::mock(Clientlix\App::class), '5'))
        ->toThrow(new Clientlix\InformationException('CSRF token invalid', null, 403));
})->with(['missing' => [null], 'mismatched' => ['wrong-token']]);
