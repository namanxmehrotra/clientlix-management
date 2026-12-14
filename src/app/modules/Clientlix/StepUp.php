<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\InformationException;
use Clientlix\Mod\Client\TwoFactor;

/**
 * Re-check before risky actions (Phase 10, #68): a staff member confirms who they are again, with their authenticator
 * code or, without the app, their password, before an admin call in CALLS: payment gateways, refunds, deleting
 * clients or staff, passwords and two-factor of others, API keys, backups, rollback and security settings.
 *
 * - A confirmation (and a sign-in) counts for WINDOW seconds, like "sudo mode": several risky actions in a row ask once.
 * - Only the browser session is asked (the identity of the call is the signed-in staff member): API keys and cron
 *   are not, they have no one to ask.
 * - A refused call answers CODE; the admin pages' API helper (frontend/core/api.ts) then asks for the code or password
 *   (window.Clientlix.stepUp in clientlix-admin.js) and sends the call again.
 */
final class StepUp
{
    public const string KEY = 'clientlix_step_up';
    public const int WINDOW = 600;
    public const int CODE = 1428;

    /** The admin calls (module/method) that need a recent confirmation. */
    public const array CALLS = [
        'invoice/gateway_update', 'invoice/gateway_install', 'invoice/gateway_delete', 'invoice/gateway_copy',
        'invoice/refund', 'invoice/refund_gateway',
        'client/delete', 'client/batch_delete', 'client/change_password',
        'staff/create', 'staff/delete', 'staff/change_password', 'staff/twofactor_disable', 'staff/passkeys_remove',
        'staff/group_member_add', 'staff/group_member_remove',
        'profile/generate_api_key', 'profile/api_key_reset', 'profile/api_key_rules_save',
        'clientlix/backup_restore', 'clientlix/update_rollback', 'clientlix/signin_security_save', 'clientlix/security_settings_save',
        'extension/uninstall',
    ];

    /** Counts a confirmation (or a sign-in) from now. */
    public static function grant(\Pimple\Container $di): void
    {
        $di['session']->set(self::KEY, time());
    }

    public static function granted(\Pimple\Container $di): bool
    {
        $at = $di['session']->get(self::KEY);

        return is_int($at) && time() - $at < self::WINDOW;
    }

    public static function needed(string $mod, string $method): bool
    {
        return in_array(strtolower($mod) . '/' . strtolower($method), self::CALLS, true);
    }

    /** The admin API gate (Dispatcher core patch). */
    public static function checkCall(\Pimple\Container $di, object $identity, string $mod, string $method): void
    {
        if (!self::needed($mod, $method) || !isset($di['session'])) {
            return;
        }
        $session = $di['session']->get('admin');
        if (ApiKeyRules::isKeyCall($di) || !is_array($session) || (int) ($session['id'] ?? 0) !== (int) ($identity->id ?? -1) || !self::needed($mod, $method) || self::granted($di)) {
            return;
        }

        throw new InformationException('Confirm it is you to go on.', null, self::CODE);
    }

    /** How the staff member confirms: 'app' (authenticator code) or 'password'. */
    public static function method(\Pimple\Container $di, int $adminId): string
    {
        return TwoFactor::isOn($di, 'staff', $adminId) ? 'app' : 'password';
    }

    /** Checks the code or password (`code`, `password`) and opens the window; writes the audit log. */
    public static function confirm(\Pimple\Container $di, int $adminId, array $data, string $ip): bool
    {
        if (self::method($di, $adminId) === 'app') {
            TwoFactor::checkCode($di, 'staff', $adminId, $data['code'] ?? null, $ip);
        } else {
            TwoFactor::checkPassword($di, 'staff', $adminId, $data['password'] ?? null, $ip);
        }
        self::grant($di);
        AuditLog::write($di, 'security.step_up', ['details' => ['method' => self::method($di, $adminId)]]);

        return true;
    }
}
