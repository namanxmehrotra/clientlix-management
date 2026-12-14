<?php

declare(strict_types=1);

/**
 * Clientlix (Phase 10): SMS and WhatsApp through MSG91 (Mod\Clientlix\Messaging): mobile numbers, the Flow and
 * WhatsApp requests, and nothing sent while it is off. MSG91's replies come from a mock HTTP client.
 */

use Clientlix\Mod\Clientlix\Messaging;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

use function Tests\Helpers\container;

function msgWorld(array $state, ?array &$calls): Pimple\Container
{
    $calls = [];
    $db = Doctrine\DBAL\DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
    $db->executeStatement('CREATE TABLE mod_clientlix_state (name TEXT PRIMARY KEY, value TEXT, updated_at TEXT)');
    $db->insert('mod_clientlix_state', ['name' => 'messaging', 'value' => json_encode($state), 'updated_at' => '2026-12-14']);
    $di = container();
    $em = Mockery::mock();
    $em->allows('getConnection')->andReturn($db);
    $di['em'] = $em;
    $di['http_client'] = new MockHttpClient(function (string $method, string $url, array $options) use (&$calls): MockResponse {
        $calls[] = [$url, json_decode((string) $options['body'], true), $options['normalized_headers']['authkey'][0] ?? ''];

        return new MockResponse('{"type":"success","message":"3567686f6c"}');
    });

    return $di;
}

test('mobile numbers become country code and number', function (): void {
    expect(Messaging::phone('98431 76540'))->toBe('919843176540')
        ->and(Messaging::phone('098431 76540'))->toBe('919843176540')
        ->and(Messaging::phone('+91 98431-76540'))->toBe('919843176540')
        ->and(Messaging::phone('9843176540', '91'))->toBe('919843176540')
        ->and(Messaging::phone('919843176540', '+91'))->toBe('919843176540')
        ->and(Messaging::phone('2025550143', '1'))->toBe('12025550143')
        ->and(Messaging::phone('011 2345 6789'))->toBeNull()
        ->and(Messaging::phone('5843176540', '91'))->toBeNull()
        ->and(Messaging::phone(''))->toBeNull();
});

test('a message goes as an MSG91 Flow and a WhatsApp template with the values in order', function (): void {
    $di = msgWorld(['enabled' => true, 'channel' => 'both', 'authkey' => 'AUTHKEY123456', 'sms_paid' => 'flow-paid', 'wa_paid' => 'payment_received', 'wa_number' => '919000000001', 'wa_namespace' => 'ns1'], $calls);
    expect(Messaging::send($di, 'paid', '919843176540', ['Asha Rao', 'CLX00005', '₹1,180.00']))->toBe(['sms', 'whatsapp']);
    expect($calls[0][0])->toBe('https://control.msg91.com/api/v5/flow')
        ->and($calls[0][2])->toBe('authkey: AUTHKEY123456')
        ->and($calls[0][1])->toBe(['template_id' => 'flow-paid', 'short_url' => '0', 'recipients' => [['mobiles' => '919843176540', 'var1' => 'Asha Rao', 'var2' => 'CLX00005', 'var3' => '₹1,180.00']]]);
    $template = $calls[1][1]['payload']['template'];
    expect($calls[1][1]['integrated_number'])->toBe('919000000001')
        ->and($template['name'])->toBe('payment_received')
        ->and($template['namespace'])->toBe('ns1')
        ->and($template['to_and_components'][0])->toBe(['to' => ['919843176540'], 'components' => ['body_1' => ['type' => 'text', 'value' => 'Asha Rao'], 'body_2' => ['type' => 'text', 'value' => 'CLX00005'], 'body_3' => ['type' => 'text', 'value' => '₹1,180.00']]]);
});

test('nothing is sent while off, without a template, or without a mobile', function (): void {
    expect(Messaging::send(msgWorld(['enabled' => false, 'authkey' => 'AUTHKEY123456', 'sms_paid' => 'f'], $calls), 'paid', '919843176540', ['x']))->toBe([])
        ->and($calls)->toBe([]);
    expect(Messaging::send(msgWorld(['enabled' => true, 'authkey' => 'AUTHKEY123456'], $calls), 'paid', '919843176540', ['x']))->toBe([])
        ->and(Messaging::send(msgWorld(['enabled' => true, 'authkey' => 'AUTHKEY123456', 'sms_paid' => 'f'], $calls), 'paid', null, ['x']))->toBe([]);
});

test('the auth key is never shown and is kept when left empty', function (): void {
    $di = msgWorld(['enabled' => false, 'authkey' => 'AUTHKEY123456'], $calls);
    $saved = Messaging::save($di, ['enabled' => '1', 'channel' => 'sms', 'authkey' => '', 'sms_signin' => 'flow-otp']);
    expect($saved)->not->toHaveKey('authkey')
        ->and($saved['has_key'])->toBeTrue()
        ->and(Messaging::settings($di, true)['authkey'])->toBe('AUTHKEY123456');
    expect(fn () => Messaging::save($di, ['enabled' => '1', 'channel' => 'whatsapp']))->toThrow(Clientlix\InformationException::class);
});
