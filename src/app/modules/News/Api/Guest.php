<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\News\Api;

use Clientlix\Mod\News\Entity\Post;
use Clientlix\PaginationOptions;

class Guest extends \Clientlix\Api\AbstractApi
{
    /**
     * Get paginated list of active news items.
     *
     * @param array $data Filtering and pagination parameters
     *
     * @return array Paginated list of news items
     */
    public function get_list(array $data): array
    {
        /** @var \Clientlix\Mod\News\Repository\PostRepository $repo */
        $repo = $this->getService()->getPostRepository();

        // Clientlix core patch: only the posts the site offers (Clientlix\Site::visible()).
        $qb = $repo->getVisibleQueryBuilder($data, \Clientlix\Site::visible($this->getDi(), 'post'));

        return $this->getDi()['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data));
    }

    /**
     * Get a single news item by ID or slug.
     *
     * @param array $data ['id' => int|null, 'slug' => string|null]
     *
     * @throws \Clientlix\InformationException if ID/slug is missing or news item not found
     */
    public function get(array $data): array
    {
        $id = $data['id'] ?? null;
        $slug = $data['slug'] ?? null;

        if (!$id && !$slug) {
            throw new \Clientlix\InformationException('ID or slug is required.');
        }

        /** @var \Clientlix\Mod\News\Repository\PostRepository $repo */
        $repo = $this->getService()->getPostRepository();

        // Clientlix core patch: a post the site does not offer is not found (Clientlix\Site::visible()).
        $ids = \Clientlix\Site::visible($this->getDi(), 'post');
        $post = $id ? $repo->findOneVisible('id', (int) $id, $ids) : $repo->findOneVisible('slug', (string) $slug, $ids);

        if (!$post instanceof Post) {
            // Clientlix core patch (ext news): a missing, scheduled or expired post is a 404, not a 500.
            throw new \Clientlix\InformationException('News item not found.', [], 404);
        }

        /**@todo Doctrine: Replace with actual Admin entity once it's migrated to Doctrine. */
        $admin = $post->getAdminId() === null ? [] : $repo->findAdminSummary($post->getAdminId()) ?? [];

        $post->setAdminData($admin);

        return $post->toApiArray();
    }
}
