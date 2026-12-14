<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10, #70): API key limits (Mod\Clientlix\ApiKeyRules), on an in-memory SQLite database.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Clientlix\ApiKeyRules;

function apiKeyRulesWorld(): Pimple\Container
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientlix_state (name TEXT PRIMARY KEY, value TEXT NOT NULL, updated_at TEXT NOT NULL)');
    $db->executeStatement('CREATE TABLE audit_log (id INTEGER PRIMARY KEY)');
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->shouldReceive('getConnection')->andReturn($db);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['logger'] = new Clientlix\Log();

    return $di;
}

test('a key without limits works from anywhere, with no expiry', function (): void {
    $di = apiKeyRulesWorld();

    expect(ApiKeyRules::get($di, 4))->toBe(['ips' => [], 'expires' => null]);
    ApiKeyRules::check($di, 4, '198.51.100.7');
    expect(true)->toBeTrue();
});

test('a key limited to addresses and networks refuses others; an expired key is refused', function (): void {
    $di = apiKeyRulesWorld();
    $saved = ApiKeyRules::save($di, 4, ['ips' => "203.0.113.10\n198.51.100.0/24, 2001:db8::/32", 'expires' => date('Y-m-d', strtotime('+30 days'))]);

    expect($saved['ips'])->toBe(['203.0.113.10', '198.51.100.0/24', '2001:db8::/32']);
    ApiKeyRules::check($di, 4, '198.51.100.200');
    ApiKeyRules::check($di, 4, '2001:db8::5');
    expect(fn () => ApiKeyRules::check($di, 4, '192.0.2.1'))->toThrow(InformationException::class, 'may not be used from 192.0.2.1')
        // Another staff member's key is not limited.
        ->and(ApiKeyRules::get($di, 5)['ips'])->toBe([]);

    // Expired (a date in the past, written directly as a save refuses it).
    $di['em']->getConnection()->executeStatement('UPDATE mod_clientlix_state SET value = ?', [json_encode(['4' => ['ips' => [], 'expires' => '2020-01-01']])]);
    expect(fn () => ApiKeyRules::check($di, 4, '198.51.100.200'))->toThrow(InformationException::class, 'has expired');
});

test('bad addresses and dates are refused, and empty limits remove the rule', function (): void {
    $di = apiKeyRulesWorld();

    expect(fn () => ApiKeyRules::save($di, 4, ['ips' => 'example.com']))->toThrow(InformationException::class, 'Not an IP address or network')
        ->and(fn () => ApiKeyRules::save($di, 4, ['ips' => '10.0.0.0/40']))->toThrow(InformationException::class, 'Not an IP address or network')
        ->and(fn () => ApiKeyRules::save($di, 4, ['expires' => '31/12/2030']))->toThrow(InformationException::class, 'YYYY-MM-DD')
        ->and(fn () => ApiKeyRules::save($di, 4, ['expires' => '2020-01-01']))->toThrow(InformationException::class, 'from today on');

    ApiKeyRules::save($di, 4, ['ips' => '203.0.113.10']);
    ApiKeyRules::save($di, 4, ['ips' => '', 'expires' => '']);
    expect(ApiKeyRules::get($di, 4))->toBe(['ips' => [], 'expires' => null]);
});
