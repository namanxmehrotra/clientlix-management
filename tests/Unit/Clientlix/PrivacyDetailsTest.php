<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 8, #254): clients choose which optional profile details they share, and the data export is a ZIP.
 */

use Clientlix\InformationException;
use Clientlix\Mod\Client\Privacy;

function privacyDetailsDi(array $required = []): array
{
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE client (id INTEGER PRIMARY KEY, phone_cc TEXT, phone TEXT, birthday TEXT, gender TEXT, company TEXT, company_vat TEXT, company_number TEXT, address_2 TEXT, updated_at TEXT)');
    $db->executeStatement("INSERT INTO client VALUES (1, '91', '9876543210', '1990-04-02', '', 'Medialix', '19ABCDE1234F1Z5', '', 'Flat 2', NULL)");
    $em = Mockery::mock(Doctrine\ORM\EntityManagerInterface::class);
    $em->allows('getConnection')->andReturn($db);
    $di = new Pimple\Container();
    $di['em'] = $em;
    $di['mod_config'] = $di->protect(fn (string $m): array => ['required' => $required]);
    $di['logger'] = new Tests\Helpers\TestLogger();

    return [$di, $db];
}

test('the client sees the optional details they gave, without the required ones', function (): void {
    [$di] = privacyDetailsDi(['company']);
    $details = Privacy::sharedDetails($di, 1);

    expect(array_column($details, 'field'))->toBe(['phone', 'birthday', 'company_vat', 'address_2'])
        ->and($details[0]['value'])->toBe('+91 9876543210');
});

test('removing details erases them, the phone with its country code', function (): void {
    [$di, $db] = privacyDetailsDi();
    expect(Privacy::removeDetails($di, 1, ['phone', 'address_2']))->toBe(['phone', 'address_2']);
    $row = $db->fetchAssociative('SELECT phone_cc, phone, address_2, company FROM client WHERE id = 1');
    expect($row)->toBe(['phone_cc' => null, 'phone' => null, 'address_2' => null, 'company' => 'Medialix']);
});

test('a required or unknown detail cannot be removed, and nothing at all is refused', function (): void {
    [$di, $db] = privacyDetailsDi(['phone']);
    expect(fn () => Privacy::removeDetails($di, 1, ['phone']))->toThrow(InformationException::class)
        ->and(fn () => Privacy::removeDetails($di, 1, ['email']))->toThrow(InformationException::class, 'Unknown profile detail.')
        ->and(fn () => Privacy::removeDetails($di, 1, []))->toThrow(InformationException::class, 'Choose the details to remove.')
        ->and($db->fetchOne('SELECT phone FROM client WHERE id = 1'))->toBe('9876543210');
});
