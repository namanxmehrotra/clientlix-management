<?php

declare(strict_types=1);

namespace Clientlix\Mod\Client;

use Clientlix\InformationException;
use Doctrine\DBAL\ArrayParameterType;

/**
 * The client groups a client is in (client_group_members). A client can be in several; `client.client_group_id`
 * keeps the first of them, so the old single-group API (`group_id`) and its callers still answer. Every check that
 * gives a discount, an exemption or access uses all of them (ids()).
 */
final class Groups
{
    /** @return list<int> */
    public static function ids(\Pimple\Container $di, int $clientId): array
    {
        // Clientlix (Phase 8, #1595): a list page primes the groups of its clients in one query (prime()).
        if (isset($di['request_cache']) && $di['request_cache']->offsetExists('client.groups.' . $clientId)) {
            return $di['request_cache']['client.groups.' . $clientId];
        }

        return array_map(intval(...), $di['dbal']->fetchFirstColumn('SELECT client_group_id FROM client_group_members WHERE client_id = ? ORDER BY client_group_id', [$clientId]));
    }

    /**
     * Clientlix (Phase 8, #1595): loads the groups of many clients in one query for this request, so a list of
     * clients does not ask once per client. set() forgets a client's primed groups.
     *
     * @param list<int> $clientIds
     */
    public static function prime(\Pimple\Container $di, array $clientIds): void
    {
        $clientIds = array_values(array_unique(array_map(intval(...), $clientIds)));
        if ($clientIds === [] || !isset($di['request_cache'])) {
            return;
        }
        $groups = array_fill_keys($clientIds, []);
        foreach ($di['dbal']->fetchAllAssociative('SELECT client_id, client_group_id FROM client_group_members WHERE client_id IN (' . implode(',', $clientIds) . ') ORDER BY client_group_id') as $row) {
            $groups[(int) $row['client_id']][] = (int) $row['client_group_id'];
        }
        foreach ($groups as $id => $ids) {
            $di['request_cache']['client.groups.' . $id] = $ids;
        }
    }

    /**
     * The group ids staff gave, checked: empty values are dropped (the form's empty hidden input clears the list).
     *
     * @return list<int>
     */
    public static function valid(\Pimple\Container $di, array $groupIds): array
    {
        $ids = [];
        foreach (array_filter($groupIds, static fn ($id): bool => !empty($id)) as $id) {
            $int = filter_var($id, FILTER_VALIDATE_INT);
            if ($int === false || $int <= 0) {
                throw new InformationException('Invalid client group ID: :id', [':id' => $id]);
            }
            $ids[$int] = $int;
        }
        $ids = array_values($ids);
        if ($ids !== [] && count($di['dbal']->fetchFirstColumn('SELECT id FROM client_group WHERE id IN (?)', [$ids], [ArrayParameterType::INTEGER])) !== count($ids)) {
            throw new InformationException('Client group not found');
        }

        return $ids;
    }

    /**
     * Puts the client in exactly these groups (checked with valid()), the first one also in `client.client_group_id`.
     * Returns that first group (null: none).
     */
    public static function set(\Pimple\Container $di, int $clientId, array $groupIds): ?int
    {
        if (isset($di['request_cache'])) {
            unset($di['request_cache']['client.groups.' . $clientId]);
        }
        $ids = self::valid($di, $groupIds);
        $di['dbal']->transactional(static function ($db) use ($clientId, $ids): void {
            $db->delete('client_group_members', ['client_id' => $clientId]);
            foreach ($ids as $id) {
                $db->insert('client_group_members', ['client_id' => $clientId, 'client_group_id' => $id]);
            }
            $db->update('client', ['client_group_id' => $ids[0] ?? null], ['id' => $clientId]);
        });

        return $ids[0] ?? null;
    }
}
