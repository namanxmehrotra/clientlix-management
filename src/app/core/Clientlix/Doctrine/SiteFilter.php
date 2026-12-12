<?php

declare(strict_types=1);

namespace Clientlix\Doctrine;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

/**
 * Clientlix: narrows a staff list of clients, tickets or sent emails to one site (Clientlix\Site::filtered(), which enables it
 * only around that list's query). The `site` column is not mapped in the entities, so the condition is added in SQL.
 * Only the table in the `table` parameter is narrowed (a client subquery of the ticket search is not); a ticket
 * without its own site is on its client's, or with `apart` (the primary site keeps its records apart) on the primary
 * site, as Clientlix\Site::keySql(). `site` is the stored key, `primary` the primary site (no key); `staff` the stored
 * keys the staff member may view, with `staff_primary` the primary site too (as Clientlix\Site::amongSql()).
 */
final class SiteFilter extends SQLFilter
{
    public const string NAME = 'clientlix_site';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        $table = $targetEntity->getTableName();
        if (!in_array($table, ['client', 'support_ticket', 'activity_client_email'], true) || "'" . $table . "'" !== $this->getParameter('table')) {
            return '';
        }
        // A client and a sent email by their own site.
        $site = $table !== 'support_ticket' || $this->hasParameter('apart') ? $targetTableAlias . '.site'
            : "COALESCE({$targetTableAlias}.site, (SELECT cf_c.site FROM client cf_c WHERE cf_c.id = {$targetTableAlias}.client_id))";

        $where = [];
        if ($this->hasParameter('site')) {
            $where[] = $site . ' = ' . $this->getParameter('site');
        } elseif ($this->hasParameter('primary')) {
            // Clientlix core patch: an explicitly primary ticket also matches the primary staff filter.
            $where[] = "NULLIF({$site}, '') IS NULL";
        }
        if ($this->hasParameter('staff')) {
            $keys = $this->getParameterList('staff');
            $where[] = '(' . ($this->hasParameter('staff_primary') ? "NULLIF({$site}, '') IS NULL OR " : '') . ($keys === '' ? '1 = 0' : "{$site} IN ({$keys})") . ')';
        }

        return implode(' AND ', $where);
    }
}
