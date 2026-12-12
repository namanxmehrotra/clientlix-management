<?php

declare(strict_types=1);

namespace Clientlix\Mod\Support;

use Clientlix\Tools;
use Doctrine\DBAL\Connection;

/**
 * Clientlix: knowledge base categories hidden from clients, as WHMCS's "Hidden" category setting.
 *
 * Clients and guests do not see a hidden category or its articles: the knowledge base lists, search
 * and ticket suggestions leave them out (guest kb_category_get_list and kb_article_get_list), and its
 * page and its articles' pages are not found (guest kb_category_get and kb_article_get). Staff see
 * and edit everything as before. For staff notes, or articles kept but no longer offered.
 *
 * Saved on the category's page ("Hidden from clients"); table support_kb_category_hidden holds the
 * hidden ones. Clients and guests also do not see the categories the site does not offer (notShown()).
 */
final class HiddenKbCategories
{
    public const TABLE = 'support_kb_category_hidden';

    /**
     * The hidden categories' ids.
     *
     * @return list<int>
     */
    public static function ids(\Pimple\Container $di): array
    {
        try {
            return array_map(intval(...), self::db($di)->fetchFirstColumn('SELECT category_id FROM ' . self::TABLE . ' ORDER BY category_id'));
        } catch (\Throwable) {
            // Table not made yet (pack installer not run): nothing is hidden.
            return [];
        }
    }

    public static function isHidden(\Pimple\Container $di, ?int $categoryId): bool
    {
        return $categoryId !== null && in_array($categoryId, self::ids($di), true);
    }

    /**
     * What clients and guests do not see here: the hidden categories and those the site does not offer
     * (Clientlix\Site::visible()). The category list is read only when the site limits them.
     *
     * @return list<int>
     */
    public static function notShown(\Pimple\Container $di): array
    {
        $hidden = self::ids($di);
        $offered = \Clientlix\Site::visible($di, 'kb_category');
        if ($offered === null) {
            return $hidden;
        }
        $all = array_map(intval(...), self::db($di)->fetchFirstColumn('SELECT id FROM support_kb_article_category'));

        return array_values(array_unique([...$hidden, ...array_diff($all, $offered)]));
    }

    /** Saves a category's "Hidden from clients" from its page (core patch in Api\Admin::kb_category_update()). */
    public static function save(\Pimple\Container $di, int $categoryId, mixed $hidden): void
    {
        $db = self::db($di);
        $hidden = Tools::normalizeBoolean($hidden, false);
        self::withTable($di, static function () use ($db, $categoryId, $hidden): void {
            if (!$hidden) {
                $db->delete(self::TABLE, ['category_id' => $categoryId]);
            } elseif ($db->fetchOne('SELECT 1 FROM ' . self::TABLE . ' WHERE category_id = ?', [$categoryId]) === false) {
                $db->insert(self::TABLE, ['category_id' => $categoryId, 'hidden_at' => date('Y-m-d H:i:s')]);
            }
        });
    }

    /** A deleted category's setting (core patch in Api\Admin::kb_category_delete()). */
    public static function forget(\Pimple\Container $di, int $categoryId): void
    {
        try {
            self::db($di)->delete(self::TABLE, ['category_id' => $categoryId]);
        } catch (\Throwable) {
        }
    }

    /**
     * Category list rows (staff) with `hidden` added.
     *
     * @param array<mixed> $rows
     *
     * @return array<mixed>
     */
    public static function withFlags(\Pimple\Container $di, array $rows): array
    {
        $hidden = self::ids($di);
        foreach ($rows as $key => $row) {
            if (is_array($row) && isset($row['id'])) {
                $rows[$key]['hidden'] = in_array((int) $row['id'], $hidden, true);
            }
        }

        return $rows;
    }

    private static function withTable(\Pimple\Container $di, callable $query): void
    {
        try {
            $query();
        } catch (\Doctrine\DBAL\Exception\TableNotFoundException) {
            \Clientlix\Mod\Clientlix\Service::ensureTables($di, true);
            $query();
        }
    }

    private static function db(\Pimple\Container $di): Connection
    {
        return $di['em']->getConnection();
    }
}
