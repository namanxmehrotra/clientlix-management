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
 *Emails history listing and management.
 */

namespace Clientlix\Mod\Email\Api;

use Clientlix\PaginationOptions;
use Clientlix\Validation\Api\RequiredParams;

class Client extends \Clientlix\Api\AbstractApi
{
    /**
     * Get list of emails system had sent to client.
     *
     * @return array - paginated list
     */
    public function get_list($data)
    {
        $client = $this->getIdentity();
        $data['client_id'] = $client->id;
        // Clientlix core patch: the client area of a site that keeps its records apart lists the emails built on that site only (Clientlix\Site::recordScope()).
        $scope = \Clientlix\Site::scopeSql($this->getDi(), 'site', null);
        $data['bf_site_ids'] = $scope === null ? null : array_map('intval', $this->getDi()['dbal']->fetchFirstColumn('SELECT id FROM activity_client_email WHERE client_id = ? AND ' . $scope[0], [(int) $client->id, ...$scope[1]]));

        $repo = $this->getService()->getActivityClientEmailRepository();

        return $this->getDi()['pager']->paginateDoctrineQuery(
            $repo->getSearchQueryBuilder($data),
            PaginationOptions::fromArray($data),
        );
    }

    /**
     * Get email details.
     *
     * @return array
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Email ID was not passed'])]
    public function get($data)
    {
        $model = $this->clientEmail((int) $data['id']);

        return $model->toApiArray();
    }

    /**
     * Resend email to client once again.
     *
     * @return bool
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Email ID was not passed'])]
    public function resend($data)
    {
        $client = $this->getIdentity();

        $this->getDi()['rate_limiter']->consumeOrThrow('client_email_resend_ip', (string) $this->getIp());
        $this->getDi()['rate_limiter']->consumeOrThrow('client_email_resend_account', 'client:' . $client->id);

        $model = $this->clientEmail((int) $data['id']);

        return $this->getService()->resend($model);
    }

    /**
     * Remove email from system.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Email ID was not passed'])]
    public function delete($data): bool
    {
        $em = $this->getDi()['em'];
        $model = $this->clientEmail((int) $data['id']);
        $em->remove($model);
        $em->flush();

        return true;
    }

    /** Clientlix core patch: the client's email; on a site that keeps its records apart, one built on that site (Clientlix\Site::recordScope()). */
    private function clientEmail(int $id): \Clientlix\Mod\Email\Entity\ActivityClientEmail
    {
        $scope = \Clientlix\Site::scopeSql($this->getDi(), 'site', null);
        if ($scope !== null && $this->getDi()['dbal']->fetchOne('SELECT 1 FROM activity_client_email WHERE id = ? AND ' . $scope[0], [$id, ...$scope[1]]) === false) {
            throw new \Clientlix\InformationException('Email not found', [], 404);
        }

        return $this->getService()->getActivityClientEmailRepository()->findOneForClientByIdOrFail((int) $this->getIdentity()->id, $id);
    }
}
