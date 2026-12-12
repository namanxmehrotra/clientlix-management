<?php

declare(strict_types=1);

/**
 * Clientlix: what a hosting panel's server manager offers the Clientlix pages (Panels::PANELS
 * lists the panels and the features each one has). Implemented by the server managers Clientlix
 * ships, such as Server_Manager_Enhance.
 */

namespace Clientlix\Mod\Servicehosting\Panel;

interface PanelManager
{
    /**
     * The panel's plans (Plans::list() matches them to hosting plans).
     *
     * @return list<array<string, mixed>>
     */
    public function listPackages(): array;

    /**
     * What the account uses (feature "usage").
     */
    public function clientlixUsage(\Server_Account $account): array;

    /**
     * The server the account's website runs on (feature "server").
     *
     * @return array{hostname: string, ip: ?string}
     */
    public function clientlixServer(\Server_Account $account): array;

    /**
     * The domains of the client's websites on the account, its own first (the Email and DNS tabs' picker).
     *
     * @return list<string>
     */
    public function clientlixWebsites(\Server_Account $account): array;

    /**
     * The email accounts of one of the account's websites, '' = its own (feature "email").
     */
    public function clientlixMailboxes(\Server_Account $account, string $website = ''): Mailboxes;

    /**
     * One website's domains ('' = the account's own) and the addresses its DNS should point to (feature "dns").
     *
     * @return array{domains: list<array{domain: string, kind: string}>, web_ips: list<string>, mail_ips: list<string>, mail_host: string}
     */
    public function clientlixDomains(\Server_Account $account, string $website = ''): array;

    public function clientlixBackups(\Server_Account $account): array;

    /** @return array{domain: string, startedAt: string} */
    public function clientlixRestore(\Server_Account $account, string $websiteId, int $backupId, bool $includeEmails): array;
}
