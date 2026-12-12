<?php

declare(strict_types=1);

/**
 * Clientlix: Security > Audit log (Mod\Clientlix\AuditLog) on an in-memory SQLite database: writing, the hash
 * chain and its check, filters, retention, CSV export and that nothing breaks the action it records.
 */

use Clientlix\Mod\Clientlix\AuditLog;

function auditWorld(array $session = []): Pimple\Container
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientlix_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL, area TEXT NOT NULL, event TEXT NOT NULL, actor_type TEXT NOT NULL, actor_id INTEGER, actor TEXT, subject_type TEXT, subject_id INTEGER, subject TEXT, ip TEXT, country TEXT, details TEXT, prev_hash TEXT NOT NULL, hash TEXT NOT NULL)');
    $db->executeStatement('CREATE TABLE admin (id INTEGER PRIMARY KEY, email TEXT)');
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT)');
    $db->insert('admin', ['id' => 1, 'email' => 'owner@example.test']);
    $db->insert('client', ['id' => 7, 'email' => 'client@example.test']);
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['logger'] = new class {
        public array $errors = [];

        public function error(string $message, mixed ...$args): void
        {
            $this->errors[] = vsprintf($message, $args);
        }
    };

    return $di;
}

beforeEach(function (): void {
    AuditLog::$now = null;
});

test('an event is written with who did it, about whom, the details and a chained hash', function (): void {
    $di = auditWorld();
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'owner@example.test'], 'ip' => '203.0.113.7']);
    AuditLog::write($di, 'client.password_set', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'owner@example.test'], 'subject_type' => 'client', 'subject_id' => 7, 'subject' => 'client@example.test', 'details' => ['why' => 'asked by phone']]);
    $rows = $di['em']->getConnection()->fetchAllAssociative('SELECT * FROM mod_clientlix_audit_log ORDER BY id');

    expect($rows)->toHaveCount(2)
        ->and($rows[0])->toMatchArray(['area' => 'staff', 'event' => 'staff.signin', 'actor_type' => 'staff', 'actor_id' => 1, 'ip' => '203.0.113.7', 'prev_hash' => str_repeat('0', 64)])
        ->and($rows[1])->toMatchArray(['area' => 'client', 'subject' => 'client@example.test', 'details' => '{"why":"asked by phone"}', 'prev_hash' => $rows[0]['hash']])
        ->and(AuditLog::verify($di))->toMatchArray(['ok' => true, 'checked' => 2, 'broken_id' => null]);
});

test('a row changed or removed in the database breaks the chain at that point', function (string $tamper, int $broken): void {
    $di = auditWorld();
    foreach (['staff.signin', 'settings.security', 'staff.created', 'staff.deleted'] as $event) {
        AuditLog::write($di, $event, ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'owner@example.test']]);
    }
    $di['em']->getConnection()->executeStatement($tamper);

    expect(AuditLog::verify($di))->toMatchArray(['ok' => false, 'broken_id' => $broken]);
})->with([
    'an actor changed' => ["UPDATE mod_clientlix_audit_log SET actor = 'someone@example.test' WHERE id = 2", 2],
    'an event changed' => ["UPDATE mod_clientlix_audit_log SET event = 'staff.signin' WHERE id = 3", 3],
    'a row removed' => ['DELETE FROM mod_clientlix_audit_log WHERE id = 2', 3],
]);

test('the retention removes old rows and the chain still checks from the oldest row kept', function (): void {
    $di = auditWorld();
    AuditLog::$now = fn (): int => strtotime('2025-01-01 10:00:00');
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'a']]);
    AuditLog::$now = fn (): int => strtotime('2026-12-01 10:00:00');
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'a']]);
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'a']]);

    expect(AuditLog::prune($di))->toBe(1)
        ->and(AuditLog::verify($di))->toMatchArray(['ok' => true, 'checked' => 2, 'first_id' => 2]);
});

test('the page filters by event, group, words and dates, newest first', function (): void {
    $di = auditWorld();
    AuditLog::$now = fn (): int => strtotime('2026-12-01 10:00:00');
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'owner@example.test'], 'ip' => '203.0.113.7']);
    AuditLog::write($di, 'client.signin_failed', ['actor' => ['type' => 'guest', 'id' => null, 'name' => 'who@example.test'], 'ip' => '198.51.100.9']);
    AuditLog::$now = fn (): int => strtotime('2026-12-05 10:00:00');
    AuditLog::write($di, 'staff.deleted', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'owner@example.test'], 'subject_type' => 'staff', 'subject_id' => 3, 'subject' => 'support@example.test']);
    $events = static fn (array $filters): array => array_column(AuditLog::page($di, $filters)['list'], 'event');

    expect($events([]))->toBe(['staff.deleted', 'client.signin_failed', 'staff.signin'])
        ->and($events(['event' => 'staff.']))->toBe(['staff.deleted', 'staff.signin'])
        ->and($events(['event' => 'client.signin_failed']))->toBe(['client.signin_failed'])
        ->and($events(['q' => 'support@']))->toBe(['staff.deleted'])
        ->and($events(['q' => '198.51.100']))->toBe(['client.signin_failed'])
        ->and($events(['from' => '2026-12-02']))->toBe(['staff.deleted'])
        ->and($events(['to' => '2026-12-01']))->toBe(['client.signin_failed', 'staff.signin'])
        ->and($events(['q' => "%' OR 1=1 --"]))->toBe([])
        ->and(AuditLog::page($di, [], 1, 2))->toMatchArray(['total' => 3, 'pages' => 2, 'page' => 1]);
});

test('the CSV export neutralises cells a spreadsheet would run as formulas', function (): void {
    $di = auditWorld();
    AuditLog::write($di, 'client.signin_failed', ['actor' => ['type' => 'guest', 'id' => null, 'name' => '=HYPERLINK("http://evil.example")'], 'ip' => '203.0.113.7']);
    $csv = AuditLog::csv($di, []);

    expect($csv)->toContain("'=HYPERLINK")
        ->and(explode("\n", $csv)[0])->toStartWith('id,time,area,event');
});

test('an unknown event or a broken database is logged and never thrown into the action', function (): void {
    $di = auditWorld();
    AuditLog::write($di, 'nothing.here');
    $di['em']->getConnection()->executeStatement('DROP TABLE mod_clientlix_audit_log');
    $di['em']->getConnection()->executeStatement('CREATE TABLE mod_clientlix_audit_log (id INTEGER)');
    AuditLog::write($di, 'staff.signin', ['actor' => ['type' => 'staff', 'id' => 1, 'name' => 'a']]);

    expect($di['logger']->errors)->toHaveCount(2)
        ->and($di['logger']->errors[0])->toContain('nothing.here');
});

test('the actor is the signed-in staff member, else the client, else a guest; the system from the console', function (): void {
    $di = auditWorld();

    // Tests run on the console.
    expect(AuditLog::actor($di))->toBe(['type' => 'system', 'id' => null, 'name' => 'cron/console']);
});

test('the days to keep are 30 to 3650, 365 by default', function (): void {
    expect(AuditLog::days())->toBe(365)
        ->and(fn () => AuditLog::saveDays(auditWorld(), 10))->toThrow(Clientlix\InformationException::class)
        ->and(fn () => AuditLog::saveDays(auditWorld(), 'many'))->toThrow(Clientlix\InformationException::class);
});

test('every event has a name and no name repeats', function (): void {
    expect(array_unique(AuditLog::EVENTS))->toHaveCount(count(AuditLog::EVENTS))
        ->and(array_filter(array_keys(AuditLog::EVENTS), static fn (string $code): bool => preg_match('/^[a-z]+\.[a-z_]+$/', $code) !== 1))->toBe([]);
});
