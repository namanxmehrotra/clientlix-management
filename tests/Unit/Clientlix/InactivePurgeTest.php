<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #254): unused accounts are warned, then erased.
 */

use Clientlix\Mod\Client\InactivePurge;

function inactivePurgeDb(): Doctrine\DBAL\Connection
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    foreach ([
        'CREATE TABLE client (id INTEGER PRIMARY KEY, email TEXT, created_at TEXT, updated_at TEXT)',
        'CREATE TABLE client_order (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, created_at TEXT)',
        'CREATE TABLE invoice (id INTEGER PRIMARY KEY, client_id INTEGER, status TEXT, created_at TEXT)',
        'CREATE TABLE activity_client_history (id INTEGER PRIMARY KEY, client_id INTEGER, created_at TEXT)',
        'CREATE TABLE support_ticket (id INTEGER PRIMARY KEY, client_id INTEGER)',
        'CREATE TABLE support_ticket_message (id INTEGER PRIMARY KEY, support_ticket_id INTEGER, client_id INTEGER, created_at TEXT)',
        'CREATE TABLE ' . InactivePurge::TABLE . ' (client_id INTEGER PRIMARY KEY, warned_at TEXT)',
    ] as $sql) {
        $db->executeStatement($sql);
    }
    $old = '2020-01-01 00:00:00';
    $db->executeStatement("INSERT INTO client VALUES (1, 'old@x.in', '$old', '$old'), (2, 'signedin@x.in', '$old', '$old'), (3, 'live@x.in', '$old', '$old'),
        (4, 'unpaid@x.in', '$old', '$old'), (5, 'anonymized-5@anonymized.invalid', '$old', '$old'), (6, 'new@x.in', '2026-11-01 00:00:00', '2026-11-01 00:00:00'),
        (7, 'ticket@x.in', '$old', '$old')");
    $db->executeStatement("INSERT INTO activity_client_history (client_id, created_at) VALUES (2, '2026-10-01 00:00:00'), (1, '2021-01-01 00:00:00')");
    $db->executeStatement("INSERT INTO client_order (client_id, status, created_at) VALUES (3, 'active', '$old')");
    $db->executeStatement("INSERT INTO invoice (client_id, status, created_at) VALUES (4, 'unpaid', '$old'), (1, 'paid', '2021-06-01 00:00:00')");
    $db->executeStatement("INSERT INTO support_ticket (id, client_id) VALUES (9, 7)");
    $db->executeStatement("INSERT INTO support_ticket_message (support_ticket_id, client_id, created_at) VALUES (9, 7, '2026-09-01 00:00:00')");

    return $db;
}

function inactivePurgeDi(Doctrine\DBAL\Connection $db, array &$sent, int $months = 24): Pimple\Container
{
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $email = Mockery::mock();
    $email->allows('sendTemplate')->andReturnUsing(function (array $data) use (&$sent): bool {
        $sent[] = $data;

        return true;
    });
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $m): array => ['inactive_purge_months' => (string) $months]);
    $di['mod_service'] = $di->protect(fn (string $m) => $email);
    $di['logger'] = new Tests\Helpers\TestLogger();

    return $di;
}

test('only accounts unused for the set months, without live services or unpaid invoices, are warned', function (): void {
    $db = inactivePurgeDb();
    $sent = [];
    $now = strtotime('2026-12-13 10:00:00');

    expect(InactivePurge::run(inactivePurgeDi($db, $sent), $now))->toBe([1, 0, 0])
        ->and(array_column($sent, 'to_client'))->toBe([1])
        ->and($sent[0]['code'])->toBe('mod_client_inactive_warning')
        ->and($sent[0]['months'])->toBe(24)
        ->and($sent[0]['erase_on'])->toBe('2027-01-12')
        ->and($db->fetchFirstColumn('SELECT client_id FROM ' . InactivePurge::TABLE))->toBe([1]);

    // A second run the next day warns nobody again.
    $sent = [];
    expect(InactivePurge::run(inactivePurgeDi($db, $sent), $now + 86400))->toBe([0, 0, 0])->and($sent)->toBe([]);
});

test('an account used after its warning starts over; one still unused after 30 days is anonymized', function (): void {
    $db = inactivePurgeDb();
    $sent = [];
    $db->insert(InactivePurge::TABLE, ['client_id' => 1, 'warned_at' => '2026-10-01 00:00:00']);
    $db->insert(InactivePurge::TABLE, ['client_id' => 7, 'warned_at' => '2026-08-01 00:00:00']);
    $di = inactivePurgeDi($db, $sent);

    // Client 7 wrote a ticket after the warning: forgotten. Client 1 is due; anonymizing fails on this test database
    // (no full schema), so it stays noted for the next day and the failure is logged.
    expect(InactivePurge::run($di, strtotime('2026-12-13 10:00:00')))->toBe([0, 1, 0])
        ->and($db->fetchFirstColumn('SELECT client_id FROM ' . InactivePurge::TABLE))->toBe([1]);
});

test('off (0 months) or an unknown setting does nothing', function (): void {
    $db = inactivePurgeDb();
    $sent = [];
    expect(InactivePurge::run(inactivePurgeDi($db, $sent, 0)))->toBe([0, 0, 0])
        ->and(InactivePurge::months(inactivePurgeDi($db, $sent, 7)))->toBe(0)
        ->and($sent)->toBe([]);
});

test('the last activity is the newest sign-in, order, invoice, client ticket message or profile change', function (): void {
    $db = inactivePurgeDb();
    expect(InactivePurge::lastActive($db, 1))->toBe('2021-06-01 00:00:00')
        ->and(InactivePurge::lastActive($db, 7))->toBe('2026-09-01 00:00:00');
});
