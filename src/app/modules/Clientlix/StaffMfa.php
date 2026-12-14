<?php

declare(strict_types=1);

namespace Clientlix\Mod\Clientlix;

use Clientlix\InformationException;
use Clientlix\Mod\Client\Passkeys;
use Clientlix\Mod\Client\TwoFactor;

/**
 * Staff two-factor required (Phase 10, #67; Security → Settings → Sign-in, "Staff must use an authenticator app or a
 * passkey"): the email PIN alone is no longer enough for staff.
 *
 * - A staff member who signs in without an app or a passkey is sent to their own profile to set one up: every other
 *   admin page redirects there and every admin API call but the profile's is refused (SETUP in the session), until
 *   one is set up.
 * - A staff member with the app may no longer swap its code for an email PIN at sign-in (Staff Api Guest login_code_email).
 * - Saving the setting on needs the saving admin to have one already (SignInSecurity::save()).
 * - Locked out: `php console.php clientlix:signin-security-off --twofactor` turns it off.
 */
final class StaffMfa
{
    public const string SETUP = 'clientlix_staff_mfa_setup';

    /** The admin API calls a staff member may make while setting up: their own profile (app, passkeys, password) and sign-out. */
    public const array SETUP_CALLS = ['profile', 'staff/logout'];

    public static function required(\Pimple\Container $di): bool
    {
        return SignInSecurity::settings($di)['staff_mfa'];
    }

    /** Whether a staff member has an authenticator app or (while staff passkeys are on) a passkey. */
    public static function hasFactor(\Pimple\Container $di, int $adminId): bool
    {
        return TwoFactor::isOn($di, 'staff', $adminId) || Passkeys::count($di, 'staff', $adminId, allSites: true) > 0;
    }

    /** After a staff sign-in (Staff Service completeLogin): without a second factor while it is required, setup first. */
    public static function afterLogin(\Pimple\Container $di, int $adminId): void
    {
        // Not required: nothing to do (a setup flag left from before clears itself, pending()).
        if (!self::required($di)) {
            return;
        }
        if (!self::hasFactor($di, $adminId)) {
            $di['session']->set(self::SETUP, $adminId);
        } else {
            $di['session']->delete(self::SETUP);
        }
    }

    /**
     * Whether the signed-in staff member still has to set up a second factor. Checked live, so the flag clears itself
     * the moment the app or a passkey is added, and when the setting is switched off.
     */
    public static function pending(\Pimple\Container $di): bool
    {
        $adminId = $di['session']->get(self::SETUP);
        if ($adminId === null) {
            return false;
        }
        if (!self::required($di) || self::hasFactor($di, (int) $adminId)) {
            $di['session']->delete(self::SETUP);

            return false;
        }

        return true;
    }

    /** The admin API gate (Dispatcher core patch): only the profile's calls while setup is pending (this browser's session). */
    public static function checkCall(\Pimple\Container $di, object $identity, string $mod, string $method): void
    {
        if (!isset($di['session'])) {
            return;
        }
        $session = $di['session']->get('admin');
        if (ApiKeyRules::isKeyCall($di) || !is_array($session) || (int) ($session['id'] ?? 0) !== (int) ($identity->id ?? -1) || !self::pending($di)) {
            return;
        }
        $mod = strtolower($mod);
        if (in_array($mod, self::SETUP_CALLS, true) || in_array($mod . '/' . strtolower($method), self::SETUP_CALLS, true)) {
            return;
        }

        throw new InformationException('Your organisation requires an authenticator app or a passkey for staff. Set one up on your profile to go on.', null, 403);
    }

    /** The admin page gate (AppAdmin core patch): every page but the own profile goes there while setup is pending. */
    public static function pageAllowed(string $uri): bool
    {
        return preg_match('#^/?staff/(profile|logout)/?$#', (string) parse_url($uri, PHP_URL_PATH)) === 1;
    }
}
