<?php

declare(strict_types=1);

use Clientlix\Mod\Email\SiteMail;
use Clientlix\Site;

test('queued mail headers use the stored brand and reject an invalid override', function (): void {
    $di = Tests\Helpers\container();
    $shop = new class {
        public array $headers = ['reply_to' => null, 'bcc' => []];

        public function siteByKey(string $key): Site
        {
            return new Site("https://$key.example.test/", "$key.example.test", $key);
        }

        public function mailHeaders(Site $site): array
        {
            expect($site->key)->toBe('shop/queued');

            return $this->headers;
        }
    };
    $extension = Tests\Helpers\extensionServiceWithoutClientlix();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $di['mod_service'] = $di->protect(Tests\Helpers\moduleService(['extension' => $extension, 'shop' => $shop]));
    $module = Mockery::mock(Clientlix\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $di['mod'] = $di->protect(fn (string $name): object => $module);
    $di['site'] = new Site('https://current.example.test/', 'current.example.test', 'shop/current');
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE email_queue (id INTEGER PRIMARY KEY, site TEXT)');
    $db->insert('email_queue', ['id' => 7, 'site' => 'shop/queued']);
    $di['dbal'] = $db;

    $site = SiteMail::deliverySite($di, 7);
    expect(SiteMail::headers($di, $site))->toBe(['reply_to' => null, 'bcc' => []]);

    $shop->headers = ['bcc' => ['invalid']];
    expect(fn () => SiteMail::headers($di, $site))->toThrow(UnexpectedValueException::class);
});
