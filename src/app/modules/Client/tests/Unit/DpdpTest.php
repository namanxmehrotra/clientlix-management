<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #66): DPDP Act consent records and grievance officer (Mod\Client\Dpdp), and CERT-In's
 * 180-day floor for the audit log (Mod\Clientlix\AuditLog).
 */

use Clientlix\Mod\Client\Dpdp;
use Clientlix\Mod\Clientlix\AuditLog;

use function Tests\Helpers\container;

function dpdpWorld(array $config = []): Pimple\Container
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientlix_consent (id INTEGER PRIMARY KEY, client_id INTEGER, purpose TEXT, notice TEXT, given INTEGER, ip TEXT, created_at TEXT)');
    $di = container();
    $em = Mockery::mock();
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $module): array => $config);
    $system = Mockery::mock();
    $system->allows('getCompany')->andReturn(['terms_url' => 'https://medialix.in/terms', 'privacy_url' => '']);
    $di['mod_service'] = $di->protect(fn (): object => $system);

    return $di;
}

test('a sign-up keeps the notice the client agreed to; the list is newest first', function (): void {
    $di = dpdpWorld();
    Dpdp::signup($di, 7, '203.0.113.9');
    Dpdp::record($di, 7, 'marketing', 'Marketing email', false);
    Dpdp::signup($di, 8, null);

    $consents = Dpdp::consents($di, 7);
    expect($consents)->toHaveCount(2)
        ->and($consents[0])->toMatchArray(['purpose' => 'marketing', 'given' => false])
        ->and($consents[1])->toMatchArray(['purpose' => 'account', 'given' => true, 'notice' => 'Terms and privacy policy: https://medialix.in/terms /privacy-policy']);
});

test('the grievance officer shows only with a name and a way to reach them', function (): void {
    expect(Dpdp::grievance(dpdpWorld()))->toBeNull()
        ->and(Dpdp::grievance(dpdpWorld(['dpdp_grievance_name' => 'Naman Mehrotra'])))->toBeNull()
        ->and(Dpdp::grievance(dpdpWorld(['dpdp_grievance_name' => ' Naman Mehrotra ', 'dpdp_grievance_email' => 'grievance@medialix.in'])))
        ->toBe(['name' => 'Naman Mehrotra', 'email' => 'grievance@medialix.in', 'phone' => '']);
});

test('the audit log is kept 180 days at least, as CERT-In asks', function (): void {
    expect(AuditLog::CERT_IN_DAYS)->toBe(180)
        ->and(fn () => AuditLog::saveDays(dpdpWorld(), 90))->toThrow(Clientlix\InformationException::class);
});
