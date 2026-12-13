<?php

declare(strict_types=1);

namespace Clientlix\Mod\Client;

/**
 * Clientlix (Phase 8, #254): unused accounts are erased after a warning (System → Settings → Clients → Privacy,
 * `inactive_purge_months`: 0 off, or the months without activity).
 *
 * Activity is the newest of: a sign-in, an order, an invoice, a ticket message from the client, and the account's
 * own creation and changes. Once a day (the cron):
 *
 * 1. Accounts inactive for the set months get the warning email (mod_client_inactive_warning) and are noted
 *    (mod_clientlix_inactive_warning). At most BATCH a run, so a first run on an old install does not send all at once.
 * 2. A noted account that was used again is forgotten (it starts over).
 * 3. A noted account still unused WARNING_DAYS after the warning is anonymized (Privacy::anonymize()): the person
 *    is erased; orders, invoices and payments stay. One that cannot be (live services, unpaid invoices) stays noted
 *    and is tried again the next day; staff see why in the log.
 *
 * Accounts with live services or unpaid invoices are never warned, and anonymized accounts are skipped.
 */
final class InactivePurge
{
    public const TABLE = 'mod_clientlix_inactive_warning';
    public const EMAIL = 'mod_client_inactive_warning';
    public const MONTHS = [0, 12, 24, 36, 60];
    public const WARNING_DAYS = 30;
    public const BATCH = 50;

    public static function months(\Pimple\Container $di): int
    {
        try {
            $months = (int) (($di['mod_config']('client'))['inactive_purge_months'] ?? 0);
        } catch (\Throwable) {
            return 0;
        }

        return in_array($months, self::MONTHS, true) ? $months : 0;
    }

    /** The cron's daily run. Answers [warned, forgotten, erased]. */
    public static function run(\Pimple\Container $di, ?int $now = null): array
    {
        $months = self::months($di);
        if ($months === 0) {
            return [0, 0, 0];
        }
        $now ??= time();
        try {
            \Clientlix\Mod\Clientlix\Service::ensureTables($di);
        } catch (\Throwable) {
            // The table check failed; the queries below tell if the table is really missing.
        }
        $db = $di['em']->getConnection();
        $cutoff = date('Y-m-d H:i:s', (int) strtotime('-' . $months . ' months', $now));

        // 2. Used again since the warning: forget it.
        $forgotten = 0;
        foreach ($db->fetchAllAssociative('SELECT client_id, warned_at FROM ' . self::TABLE) as $row) {
            if (self::lastActive($db, (int) $row['client_id']) > (string) $row['warned_at']) {
                $forgotten += $db->delete(self::TABLE, ['client_id' => (int) $row['client_id']]);
            }
        }

        // 3. Warned long enough ago: erase.
        $erased = 0;
        $due = date('Y-m-d H:i:s', $now - self::WARNING_DAYS * 86400);
        foreach ($db->fetchFirstColumn('SELECT client_id FROM ' . self::TABLE . ' WHERE warned_at <= ? ORDER BY warned_at LIMIT ' . self::BATCH, [$due]) as $clientId) {
            try {
                Privacy::anonymize($di, (int) $clientId, null);
                $db->delete(self::TABLE, ['client_id' => (int) $clientId]);
                ++$erased;
                $di['logger']->setChannel('privacy')->info(sprintf('Client #%d anonymized after %d months without activity and a warning', (int) $clientId, $months));
            } catch (\Throwable $e) {
                $di['logger']->setChannel('privacy')->warning(sprintf('Inactive client #%d could not be anonymized: %s', (int) $clientId, $e->getMessage()));
            }
        }

        // 1. Newly inactive: warn.
        $warned = 0;
        $eraseOn = date('Y-m-d', $now + self::WARNING_DAYS * 86400);
        foreach (self::inactive($db, $cutoff) as $clientId) {
            try {
                $di['mod_service']('email')->sendTemplate(['code' => self::EMAIL, 'to_client' => $clientId, 'months' => $months, 'erase_on' => $eraseOn]);
            } catch (\Throwable $e) {
                $di['logger']->setChannel('privacy')->warning(sprintf('The inactive-account warning to client #%d failed: %s', $clientId, $e->getMessage()));

                continue;
            }
            $db->insert(self::TABLE, ['client_id' => $clientId, 'warned_at' => date('Y-m-d H:i:s', $now)]);
            ++$warned;
        }

        return [$warned, $forgotten, $erased];
    }

    /**
     * Accounts not warned yet, not anonymized, without live services or unpaid invoices, with no activity since
     * $cutoff; at most BATCH, the longest unused first.
     *
     * @return list<int>
     */
    public static function inactive(\Doctrine\DBAL\Connection $db, string $cutoff): array
    {
        $candidates = $db->fetchFirstColumn(
            'SELECT c.id FROM client c
             WHERE c.created_at < ? AND COALESCE(c.updated_at, c.created_at) < ? AND c.email NOT LIKE ?
               AND NOT EXISTS (SELECT 1 FROM ' . self::TABLE . ' w WHERE w.client_id = c.id)
               AND NOT EXISTS (SELECT 1 FROM client_order o WHERE o.client_id = c.id AND (o.created_at >= ? OR o.status IN (?, ?, ?, ?, ?)))
               AND NOT EXISTS (SELECT 1 FROM invoice i WHERE i.client_id = c.id AND (i.created_at >= ? OR i.status = ?))
               AND NOT EXISTS (SELECT 1 FROM activity_client_history h WHERE h.client_id = c.id AND h.created_at >= ?)
             ORDER BY COALESCE(c.updated_at, c.created_at)
             LIMIT ' . (self::BATCH * 4),
            [$cutoff, $cutoff, '%@' . Privacy::ANONYMIZED_DOMAIN, $cutoff, 'active', 'pending_setup', 'failed_setup', 'failed_renew', 'suspended', $cutoff, 'unpaid', $cutoff]
        );
        $inactive = [];
        foreach ($candidates as $id) {
            if (self::lastActive($db, (int) $id) < $cutoff) {
                $inactive[] = (int) $id;
            }
            if (count($inactive) === self::BATCH) {
                break;
            }
        }

        return $inactive;
    }

    /** The client's newest activity (Y-m-d H:i:s), '' for none. */
    public static function lastActive(\Doctrine\DBAL\Connection $db, int $clientId): string
    {
        $dates = [
            $db->fetchOne('SELECT MAX(COALESCE(updated_at, created_at)) FROM client WHERE id = ?', [$clientId]),
            $db->fetchOne('SELECT MAX(created_at) FROM activity_client_history WHERE client_id = ?', [$clientId]),
            $db->fetchOne('SELECT MAX(created_at) FROM client_order WHERE client_id = ?', [$clientId]),
            $db->fetchOne('SELECT MAX(created_at) FROM invoice WHERE client_id = ?', [$clientId]),
            $db->fetchOne("SELECT MAX(m.created_at) FROM support_ticket_message m JOIN support_ticket t ON t.id = m.support_ticket_id WHERE t.client_id = ? AND m.client_id IS NOT NULL", [$clientId]),
        ];

        return (string) max(array_map(static fn ($d): string => (string) ($d ?: ''), $dates));
    }
}
