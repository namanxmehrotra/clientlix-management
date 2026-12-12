<?php

declare(strict_types=1);

use Clientlix\Mod\Email\Entity\QueuedEmail;
use Clientlix\Mod\Email\Service;
use Clientlix\Site;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;

beforeEach(function (): void {
    $this->di = Tests\Helpers\container();
    $this->db = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $config = ORMSetup::createAttributeMetadataConfig([dirname(__DIR__, 2) . '/Entity'], true);
    $config->setProxyDir(sys_get_temp_dir());
    $config->setProxyNamespace('Clientlix\\Tests\\DoctrineProxies');
    $this->em = new EntityManager($this->db, $config);
    (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(QueuedEmail::class)]);
    $this->db->executeStatement('ALTER TABLE email_queue ADD site VARCHAR(255)');
    $this->di['em'] = $this->em;
    $this->di['dbal'] = $this->db;
    $this->di['logger'] = new Tests\Helpers\TestLogger();
    $shop = new class {
        public function siteByKey(string $key): ?Site
        {
            return $key === 'open' ? new Site('https://open.example.test/', 'open.example.test', $key) : null;
        }
    };
    $extension = Tests\Helpers\extensionServiceWithoutClientlix();
    $extension->allows('getCoreAndActiveModules')->andReturn(['shop']);
    $extension->allows('isExtensionActive')->with('mod', 'demo')->andReturn(false);
    $this->di['mod_service'] = $this->di->protect(Tests\Helpers\moduleService(['extension' => $extension, 'shop' => $shop]));
    $module = Mockery::mock(Clientlix\Module::class);
    $module->allows('hasManifest')->andReturn(true);
    $module->allows('getManifest')->andReturn(['sites' => true]);
    $module->allows('cannotRun')->andReturn(null);
    $module->allows('getConfig')->andReturn(['queue_once' => 1]);
    $this->di['mod'] = $this->di->protect(fn (): object => $module);
    $this->email = new Service();
    $this->email->setDi($this->di);
});

test('a closed brand gives the next limited mail batch to another brand', function (): void {
    foreach (['closed', 'open'] as $brand) {
        $this->email->sendMail('recipient@example.test', 'sender@example.test', $brand, 'Message');
        $this->db->update('email_queue', ['site' => 'shop/' . $brand], ['subject' => $brand]);
    }
    $this->email->batchSend();

    $closed = $this->db->fetchAssociative("SELECT status, tries FROM email_queue WHERE subject = 'closed'");
    expect($closed)->toBe(['status' => QueuedEmail::STATUS_SITE_WAIT, 'tries' => 0])
        ->and($this->email->getQueuedEmailRepository()->findDueBatch(1)[0]->getSubject())->toBe('open');
});

test('mail whose site wait is over still goes after newer due mail', function (): void {
    foreach (['closed', 'open'] as $brand) {
        $this->email->sendMail('recipient@example.test', 'sender@example.test', $brand, 'Message');
    }
    $this->db->update('email_queue', ['status' => QueuedEmail::STATUS_SITE_WAIT, 'updated_at' => '2000-01-01 00:00:00'], ['subject' => 'closed']);

    expect(array_map(fn (QueuedEmail $queue): string => $queue->getSubject(), $this->email->getQueuedEmailRepository()->findDueBatch(2)))->toBe(['open', 'closed']);
});

test('a paid-invoice email is queued for its unavailable stored brand', function (): void {
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->executeStatement('CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, site TEXT)');
    $this->db->insert('client', ['id' => 9, 'site' => 'shop/open']);
    $this->db->insert('invoice', ['id' => 7, 'client_id' => 9, 'site' => 'shop/closed']);
    $data = ['code' => 'mod_invoice_paid', 'to_client' => 9, 'invoice' => ['id' => 7], 'send_now' => true];
    $crypt = Mockery::mock(Clientlix\Crypt::class);
    $crypt->expects('encrypt')->with(json_encode($data, JSON_THROW_ON_ERROR))->andReturn('encrypted inputs');
    $this->di['crypt'] = $crypt;

    expect($this->email->sendTemplate($data))->toBeTrue()
        ->and($this->db->fetchAssociative('SELECT site, status, content FROM email_queue'))->toBe([
            'site' => 'shop/closed',
            'status' => QueuedEmail::STATUS_TEMPLATE_WAIT,
            'content' => 'encrypted inputs',
        ]);
});

test('a sign-in email asked for on the main site for an account whose brand is down is built on the main site; on a brand it is still refused', function (): void {
    $this->db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, site TEXT)');
    $this->db->insert('client', ['id' => 9, 'site' => 'shop/closed']);
    $sites = [];
    $templates = Mockery::mock(Clientlix\Mod\Email\Repository\EmailTemplateRepository::class);
    $templates->allows('findOneByActionCode')->andReturnUsing(function () use (&$sites): never {
        $sites[] = Site::current($this->di)->key;

        throw new LogicException('built');
    });
    (new ReflectionProperty(Service::class, 'templateRepository'))->setValue($this->email, $templates);
    $data = ['code' => 'mod_client_password_reset_request', 'to_client' => 9, 'hash' => 'h', 'send_now' => true];

    expect(fn () => $this->email->sendTemplate($data))->toThrow(LogicException::class, 'built')
        ->and($sites)->toBe([null]);
    $this->di['site'] = new Site('https://open.example.test/', 'open.example.test', 'shop/open');
    expect(fn () => $this->email->sendTemplate($data))->toThrow(Clientlix\SiteUnavailableException::class)
        ->and($sites)->toBe([null]);
});
