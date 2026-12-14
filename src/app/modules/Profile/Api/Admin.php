<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

/**
 * Admin profile management.
 */

namespace Clientlix\Mod\Profile\Api;

use Clientlix\Mod\Client\Entity\Client;
use Clientlix\Mod\Staff\Entity\Admin as AdminEntity;
use Clientlix\InformationException;
use Clientlix\Validation\Api\RequiredParams;

class Admin extends \Clientlix\Api\AbstractApi
{
    /**
     * Returns currently logged in staff member profile information.
     *
     * @return array
     *
     * Clientlix core patch: profile examples use the project domain.
     *
     * @example
     * <code class="response">
     * Array
     * (
     * 		[id] => 1
     *		[email] => demo@clientlix.medialix.in
     *		[pass] => 89e495e7941cf9e40e6980d14a16bf023ccd4c91
     *		[name] => Demo Administrator
     *		[signature] => Sincerely Yours, Demo Administrator
     * 		[status] => active
     *		[api_token] => 29baba87f1c120f1b7fc6b0139167003
     *		[created_at] => 1310024416
     *		[updated_at] => 1310024416
     * )
     * </code>
     */
    public function get()
    {
        return $this->getService()->getAdminIdentityArray($this->getAdminEntity());
    }

    /**
     * Clear session data and logout from system.
     */
    public function logout(): bool
    {
        $this->getDi()['session']->destroy('admin');
        $this->getDi()['logger']->info('Admin logged out');

        return true;
    }

    /**
     * Update currently logged in staff member details.
     *
     * @optional string $email - new email
     * @optional string $name - new name
     * @optional string $signature - new signature
     * @optional string $timezone - IANA timezone identifier (e.g. "America/New_York"). Used to localize dates and times shown to the staff member.
     *
     * @return bool
     *
     * @throws \Clientlix\Exception
     */
    public function update($data)
    {
        if (!is_null($data['email'] ?? null)) {
            $data['email'] = $this->getDi()['tools']->validateAndSanitizeEmail($data['email']);
            // Clientlix core patch: a new sign-in email needs the current password, as on the client side and change_password.
            $staff = $this->getAdminEntity();
            if (strcasecmp((string) $data['email'], (string) $staff->getEmail()) !== 0) {
                $this->getDi()['rate_limiter']->consumeOrThrow('profile_password_change_ip', (string) $this->getIp());
                $this->getDi()['rate_limiter']->consumeOrThrow('profile_password_change_account', 'admin:' . $staff->getId());
                if (!$this->getDi()['password']->verify((string) ($data['current_password'] ?? ''), (string) $staff->getPass())) {
                    throw new InformationException('Enter your current password to change your email address.');
                }
            }
        }

        return $this->getService()->updateAdmin($this->getAdminEntity(), $data);
    }

    /**
     * Generates new API token for currently logged in staff member.
     *
     * @return bool
     */
    public function generate_api_key($data)
    {
        return $this->getService()->generateNewApiKey($this->getAdminEntity());
    }

    /**
     * Change password for currently logged in staff member.
     *
     * @return bool
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams([
        'current_password' => 'Current password is required',
        'new_password' => 'New password is required',
        'confirm_password' => 'New password confirmation is required',
    ])]
    public function change_password($data)
    {
        $newPassword = $data['new_password'] ?? null;
        $this->getDi()['validator']->isPasswordStrong($newPassword);

        if ($newPassword != $data['confirm_password']) {
            throw new InformationException('Passwords do not match');
        }

        $staff = $this->getAdminEntity();

        $this->getDi()['rate_limiter']->consumeOrThrow('profile_password_change_ip', (string) $this->getIp());
        $this->getDi()['rate_limiter']->consumeOrThrow('profile_password_change_account', 'admin:' . $staff->getId());

        if (!$this->getDi()['password']->verify($data['current_password'], $staff->getPass())) {
            throw new InformationException('Current password incorrect');
        }

        $this->getService()->invalidateSessions();

        return $this->getService()->changeAdminPassword($staff, $data['new_password']);
    }

    /**
     * Clientlix: the staff member's own authenticator sign-in (Client/TwoFactor.php, the staff
     * profile): {enabled, backup, enabled_at}.
     */
    public function twofactor_get(): array
    {
        // Phase 10: `setup_required` while staff must set up an app or passkey before anything else (Clientlix/StaffMfa.php).
        return \Clientlix\Mod\Client\TwoFactor::statusFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId())
            + ['setup_required' => \Clientlix\Mod\Clientlix\StaffMfa::pending($this->getDi()), 'staff_required' => \Clientlix\Mod\Clientlix\StaffMfa::required($this->getDi())];
    }

    /** Phase 10 (#70): this staff member's API key limits: {ips, expires} (Clientlix/ApiKeyRules.php). */
    public function api_key_rules_get(): array
    {
        return \Clientlix\Mod\Clientlix\ApiKeyRules::get($this->getDi(), (int) $this->getAdminEntity()->getId());
    }

    /** Phase 10 (#70): saves `ips` (addresses or CIDR networks, one per line) and `expires` (YYYY-MM-DD or empty). */
    public function api_key_rules_save($data): array
    {
        return \Clientlix\Mod\Clientlix\ApiKeyRules::save($this->getDi(), (int) $this->getAdminEntity()->getId(), is_array($data) ? $data : []);
    }

    /** Phase 10 (#68): how this staff member confirms a risky action: {method: app|password, window: seconds}. */
    public function stepup_get(): array
    {
        return ['method' => \Clientlix\Mod\Clientlix\StepUp::method($this->getDi(), (int) $this->getAdminEntity()->getId()), 'window' => \Clientlix\Mod\Clientlix\StepUp::WINDOW];
    }

    /** Phase 10 (#68): confirms with `code` (authenticator app) or `password`; risky actions then go through for a while. */
    public function stepup_confirm($data): bool
    {
        return \Clientlix\Mod\Clientlix\StepUp::confirm($this->getDi(), (int) $this->getAdminEntity()->getId(), is_array($data) ? $data : [], (string) $this->getIp());
    }

    /** Clientlix: a new key for the authenticator app: {secret, uri}. */
    public function twofactor_setup(): array
    {
        return \Clientlix\Mod\Client\TwoFactor::setupFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId());
    }

    /** Clientlix: switches it on with `password` and `code`; returns {backup_code}, shown once. */
    public function twofactor_enable($data): array
    {
        return \Clientlix\Mod\Client\TwoFactor::enableFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), 0, $data, (string) $this->getIp());
    }

    /** Clientlix: switches it off with `password` and `code` (or the backup code). */
    public function twofactor_disable($data): bool
    {
        \Clientlix\Mod\Client\TwoFactor::disableFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), 0, $data, (string) $this->getIp());

        return true;
    }

    /** Clientlix: a new backup code with `password`; returns {backup_code}. */
    public function twofactor_backup($data): array
    {
        return \Clientlix\Mod\Client\TwoFactor::newBackupFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), 0, $data, (string) $this->getIp());
    }

    /**
     * Clientlix core patch: the staff member's own passkeys (Client/Passkeys.php): {on, passkeys}.
     */
    public function passkey_list(): array
    {
        return \Clientlix\Mod\Client\Passkeys::listFor($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId());
    }

    /** Clientlix: the options for the browser's "create a passkey" prompt (`password`, except just after a sign-in that offered it). */
    public function passkey_options($data): array
    {
        return \Clientlix\Mod\Client\Passkeys::createOptions($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), is_array($data) ? $data : [], (string) $this->getIp());
    }

    /** Clientlix: saves the passkey the browser made: {id, name}. */
    public function passkey_add($data): array
    {
        return \Clientlix\Mod\Client\Passkeys::add($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), 0, is_array($data) ? $data : [], (string) $this->getIp());
    }

    /** Clientlix: renames one of the staff member's passkeys (`id`, `name`). */
    public function passkey_rename($data): bool
    {
        \Clientlix\Mod\Client\Passkeys::rename($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), (int) ($data['id'] ?? 0), $data['name'] ?? null);

        return true;
    }

    /** Clientlix: removes one of the staff member's passkeys (`id`, `password`). */
    public function passkey_remove($data): bool
    {
        \Clientlix\Mod\Client\Passkeys::remove($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), 0, (int) ($data['id'] ?? 0), is_array($data) ? $data : [], (string) $this->getIp());

        return true;
    }

    /** Clientlix: the layout's "Sign in faster next time" card: true once after a sign-in that offered a passkey. */
    public function passkey_offer(): bool
    {
        // The identity's id: no entity load on every admin page.
        return \Clientlix\Mod\Client\Passkeys::takeOffer($this->getDi(), 'staff', (int) $this->getIdentity()->id);
    }

    /**
     * Clientlix core patch: the staff Sign-ins tab (Clientlix/SignInHistory.php): this staff member's last
     * sign-ins, or null while the sign-in history is off.
     */
    public function signins(): ?array
    {
        return \Clientlix\Mod\Clientlix\SignInHistory::recent($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId());
    }

    /** Clientlix: signs out the session of one of this staff member's own sign-ins (`id`, a Sign-ins row). */
    #[RequiredParams(['id' => 'Sign-in ID was not passed'])]
    public function signin_end($data): bool
    {
        \Clientlix\Mod\Clientlix\SignInHistory::end($this->getDi(), 'staff', (int) $this->getAdminEntity()->getId(), (int) $data['id']);

        return true;
    }

    /**
     * Destroy / invalidate all existing sessions for the currently logged in user.
     */
    public function destroy_sessions(): bool
    {
        return $this->getService()->invalidateSessions();
    }

    /**
     * Generate new API key for a given client.
     *
     * @return string the new API key for the client
     */
    #[RequiredParams(['id' => 'Client ID was not passed'])]
    public function api_key_reset($data): string
    {
        $this->checkPermissions('client', 'manage_api_keys');

        $client = $this->getDi()['em']->getRepository(Client::class)->find($data['id'])
            ?? throw new InformationException('Client not found');

        return $this->getService()->resetApiKey($client);
    }

    private function getAdminEntity(): AdminEntity
    {
        return $this->resolveAdminEntity($this->getIdentity());
    }

    private function resolveAdminEntity(object $identity): AdminEntity
    {
        if ($identity instanceof AdminEntity) {
            return $identity;
        }

        if (!$identity instanceof \Model_Admin) {
            throw new InformationException('Admin identity not found');
        }

        $adminId = (int) $identity->id;
        $admin = $this->getDi()['em']->getRepository(AdminEntity::class)->find($adminId);
        if (!$admin instanceof AdminEntity) {
            throw new InformationException('Admin not found');
        }

        return $admin;
    }
}
