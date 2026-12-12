<?php

declare(strict_types=1);

test('each SEO action checks its staff permission', function (string $method, string $permission): void {
    $staff = Mockery::mock(Clientlix\Mod\Staff\Service::class);
    $staff->shouldReceive('checkPermissionsAndThrowException')->with('seo', $permission, Mockery::any(), Mockery::any())->once()
        ->andThrow(new Clientlix\InformationException('No permission', [], 403));
    $service = Mockery::mock(Clientlix\Mod\Seo\Service::class);
    $service->shouldNotReceive('submit', 'saveVerification');

    $di = new Pimple\Container();
    $di['mod_service'] = $di->protect(fn (string $name): object => $staff);
    $api = apiEndpoint(new Clientlix\Mod\Seo\Api\Admin());
    $api->setDi($di);
    $api->setService($service);

    expect(fn () => $api->{$method}([]))->toThrow(Clientlix\InformationException::class);
})->with([
    'submit now' => ['submit', 'manage'],
    'verification codes' => ['save_settings', 'manage_settings'],
]);
