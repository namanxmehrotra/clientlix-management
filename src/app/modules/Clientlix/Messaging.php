<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\InformationException;

/**
 * Clientlix (Phase 10): SMS and WhatsApp through MSG91, for clients in India: the sign-in code (as well as the email),
 * an invoice reminder (with each reminder email) and a payment receipt.
 *
 * Indian SMS needs DLT registration (TRAI's TCCCPR 2018): the business, its sender ID and each message template are
 * registered on a DLT portal, then added in MSG91 as a Flow. Here each message names its MSG91 Flow ID, and the values
 * go in the Flow's variables in a fixed order (below). WhatsApp uses templates approved by Meta in MSG91, with the same
 * values as body variables. A message that fails is logged and never stops the sign-in, reminder or payment.
 *
 * Variables (SMS var1..., WhatsApp body_1...):
 * - signin: the code, its minutes
 * - due: the client's name, the invoice number, the amount, the due date, the invoice link
 * - paid: the client's name, the invoice number, the amount
 */
final class Messaging
{
    public const STATE = 'messaging';
    public const EVENTS = ['signin', 'due', 'paid'];
    private const SMS_URL = 'https://control.msg91.com/api/v5/flow';
    private const WHATSAPP_URL = 'https://api.msg91.com/api/v5/whatsapp/whatsapp-outbound-message/bulk/';

    /** The settings (the auth key stays out unless $secret). */
    public static function settings(\Pimple\Container $di, bool $secret = false): array
    {
        $saved = self::state($di);
        $settings = [
            'enabled' => !empty($saved['enabled']),
            'channel' => in_array($saved['channel'] ?? '', ['sms', 'whatsapp', 'both'], true) ? $saved['channel'] : 'sms',
            'has_key' => trim((string) ($saved['authkey'] ?? '')) !== '',
            'wa_number' => (string) ($saved['wa_number'] ?? ''),
            'wa_namespace' => (string) ($saved['wa_namespace'] ?? ''),
            'wa_lang' => (string) ($saved['wa_lang'] ?? 'en'),
        ];
        foreach (self::EVENTS as $event) {
            $settings['sms_' . $event] = (string) ($saved['sms_' . $event] ?? '');
            $settings['wa_' . $event] = (string) ($saved['wa_' . $event] ?? '');
        }
        if ($secret) {
            $settings['authkey'] = trim((string) ($saved['authkey'] ?? ''));
        }

        return $settings;
    }

    /** Saves the settings; an empty `authkey` keeps the saved one. */
    public static function save(\Pimple\Container $di, array $data): array
    {
        $saved = self::state($di);
        $key = trim((string) ($data['authkey'] ?? ''));
        $new = [
            'enabled' => !empty($data['enabled']) && (string) $data['enabled'] !== '0',
            'channel' => in_array($data['channel'] ?? '', ['sms', 'whatsapp', 'both'], true) ? $data['channel'] : 'sms',
            'authkey' => $key !== '' ? $key : (string) ($saved['authkey'] ?? ''),
            'wa_number' => self::phone((string) ($data['wa_number'] ?? '')) ?? '',
            'wa_namespace' => trim((string) ($data['wa_namespace'] ?? '')),
            'wa_lang' => preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', (string) ($data['wa_lang'] ?? '')) === 1 ? (string) $data['wa_lang'] : 'en',
        ];
        if ($key !== '' && preg_match('/^[A-Za-z0-9]{10,64}$/', $key) !== 1) {
            throw new InformationException('The MSG91 auth key has letters and digits only.');
        }
        foreach (self::EVENTS as $event) {
            foreach (['sms_', 'wa_'] as $prefix) {
                $value = trim((string) ($data[$prefix . $event] ?? ''));
                if ($value !== '' && preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $value) !== 1) {
                    throw new InformationException('Template IDs and names have letters, digits, - and _ only.');
                }
                $new[$prefix . $event] = $value;
            }
        }
        if ($new['enabled'] && $new['authkey'] === '') {
            throw new InformationException('Enter your MSG91 auth key first.');
        }
        if ($new['enabled'] && $new['channel'] !== 'sms' && $new['wa_number'] === '') {
            throw new InformationException('Enter your WhatsApp business number in MSG91 for WhatsApp messages.');
        }
        self::store($di, $new);
        AuditLog::write($di, 'security.settings', ['details' => ['messaging' => $new['enabled'] ? $new['channel'] : 'off']]);

        return self::settings($di);
    }

    /**
     * An Indian or international mobile number as MSG91 takes it: country code and number, digits only (919843176540).
     * A 10-digit Indian mobile without a code gets 91. Null when it is no mobile number.
     */
    public static function phone(string $number, string $countryCode = ''): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $number);
        $code = (string) preg_replace('/\D/', '', $countryCode);
        $digits = ltrim($digits, '0');
        if ($code !== '') {
            // The number may already start with its country code (+91 98431 76540 in the phone field).
            $digits = str_starts_with($digits, $code) && strlen($digits) > 10 ? $digits : $code . $digits;
        } elseif (preg_match('/^[6-9]\d{9}$/', $digits) === 1) {
            $digits = '91' . $digits;
        } elseif (!str_starts_with(ltrim($number), '+') && preg_match('/^91[6-9]\d{9}$/', $digits) !== 1) {
            // Without a country code only an Indian mobile is taken; other numbers need +.
            return null;
        }
        if (str_starts_with($digits, '91') && preg_match('/^91[6-9]\d{9}$/', $digits) !== 1) {
            return null;
        }

        return preg_match('/^[1-9]\d{9,14}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Sends message $event to $mobile with $values (in the order above) on the chosen channels. Returns the channels
     * that took it; failures are logged.
     *
     * @return list<string>
     */
    public static function send(\Pimple\Container $di, string $event, ?string $mobile, array $values): array
    {
        $settings = self::settings($di, true);
        if (!$settings['enabled'] || $mobile === null || $settings['authkey'] === '' || !in_array($event, self::EVENTS, true)) {
            return [];
        }
        $values = array_values(array_map(static fn ($v): string => mb_substr((string) $v, 0, 120), $values));
        $sent = [];
        if (in_array($settings['channel'], ['sms', 'both'], true) && $settings['sms_' . $event] !== '') {
            $recipient = ['mobiles' => $mobile];
            foreach ($values as $i => $value) {
                $recipient['var' . ($i + 1)] = $value;
            }
            if (self::post($di, self::SMS_URL, $settings['authkey'], ['template_id' => $settings['sms_' . $event], 'short_url' => '0', 'recipients' => [$recipient]], 'SMS')) {
                $sent[] = 'sms';
            }
        }
        if (in_array($settings['channel'], ['whatsapp', 'both'], true) && $settings['wa_' . $event] !== '' && $settings['wa_number'] !== '') {
            $components = [];
            foreach ($values as $i => $value) {
                $components['body_' . ($i + 1)] = ['type' => 'text', 'value' => $value];
            }
            $template = ['name' => $settings['wa_' . $event], 'language' => ['code' => $settings['wa_lang'], 'policy' => 'deterministic'], 'to_and_components' => [['to' => [$mobile], 'components' => $components]]];
            if ($settings['wa_namespace'] !== '') {
                $template['namespace'] = $settings['wa_namespace'];
            }
            if (self::post($di, self::WHATSAPP_URL, $settings['authkey'], ['integrated_number' => $settings['wa_number'], 'content_type' => 'template', 'payload' => ['messaging_product' => 'whatsapp', 'type' => 'template', 'template' => $template]], 'WhatsApp')) {
                $sent[] = 'whatsapp';
            }
        }

        return $sent;
    }

    /** The sign-in code to a client's mobile, besides the email (SignInSecurity). */
    public static function signInCode(\Pimple\Container $di, string $email, string $pin, int $minutes): void
    {
        if (!self::settings($di)['enabled']) {
            return;
        }
        try {
            $client = $di['dbal']->fetchAssociative('SELECT phone_cc, phone FROM client WHERE email = ? LIMIT 1', [$email]);
        } catch (\Throwable) {
            return;
        }
        if (is_array($client)) {
            self::send($di, 'signin', self::phone((string) $client['phone'], (string) $client['phone_cc']), [$pin, (string) $minutes]);
        }
    }

    /** An invoice reminder or payment receipt to the client's mobile ($event due or paid). */
    public static function invoice(\Pimple\Container $di, string $event, int $invoiceId): void
    {
        if (!self::settings($di)['enabled']) {
            return;
        }
        try {
            $invoice = $di['db']->getExistingModelById('Invoice', $invoiceId);
            $client = $di['db']->getExistingModelById('Client', (int) $invoice->client_id);
            $service = $di['mod_service']('Invoice');
            $api = $service->toApiArray($invoice);
            $money = $di['mod_service']('Currency')->formatCurrency($event === 'paid' ? (float) ($api['total'] ?? 0) : (float) $service->getBalanceDue($invoice), (string) $invoice->currency);
            $values = [trim($client->first_name . ' ' . $client->last_name) ?: (string) $client->company, (string) $api['serie_nr'], $money];
            if ($event === 'due') {
                $values[] = $invoice->due_at ? date('d M Y', strtotime((string) $invoice->due_at)) : '';
                $values[] = (string) $di['url']->link('invoice/' . $invoice->hash);
            }
            self::send($di, $event, self::phone((string) $client->phone, (string) $client->phone_cc), $values);
        } catch (\Throwable $e) {
            $di['logger']->warning('SMS/WhatsApp %s for invoice #%s was not sent: %s', $event, $invoiceId, $e->getMessage());
        }
    }

    private static function post(\Pimple\Container $di, string $url, string $key, array $body, string $what): bool
    {
        try {
            $reply = $di['http_client']->request('POST', $url, ['timeout' => 15, 'headers' => ['authkey' => $key, 'accept' => 'application/json'], 'json' => $body])->toArray(false);
        } catch (\Throwable $e) {
            $di['logger']->warning('MSG91 %s was not sent: %s', $what, $e->getMessage());

            return false;
        }
        if (($reply['type'] ?? $reply['status'] ?? '') === 'success' || isset($reply['request_id']) || isset($reply['data'])) {
            return true;
        }
        $di['logger']->warning('MSG91 refused the %s: %s', $what, (string) ($reply['message'] ?? $reply['errors'] ?? json_encode($reply)));

        return false;
    }

    private static function state(\Pimple\Container $di): array
    {
        try {
            $json = $di['em']->getConnection()->fetchOne('SELECT value FROM mod_clientlix_state WHERE name = ?', [self::STATE]);
        } catch (\Throwable) {
            return [];
        }
        $value = is_string($json) ? json_decode($json, true) : null;

        return is_array($value) ? $value : [];
    }

    private static function store(\Pimple\Container $di, array $value): void
    {
        $db = $di['em']->getConnection();
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $now = date('Y-m-d H:i:s');
        if ($db->executeStatement('UPDATE mod_clientlix_state SET value = ?, updated_at = ? WHERE name = ?', [$json, $now, self::STATE]) === 0
            && $db->fetchOne('SELECT 1 FROM mod_clientlix_state WHERE name = ?', [self::STATE]) === false) {
            $db->insert('mod_clientlix_state', ['name' => self::STATE, 'value' => $json, 'updated_at' => $now]);
        }
    }
}
