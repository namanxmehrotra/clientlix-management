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
 * Support management module.
 */

namespace Clientlix\Mod\Support\Api;

use Clientlix\Mod\Support\Entity\CannedResponse;
use Clientlix\Mod\Support\Entity\CannedResponseCategory;
use Clientlix\Mod\Support\Entity\Helpdesk;
use Clientlix\Mod\Support\Entity\KbArticle;
use Clientlix\Mod\Support\Entity\KbArticleCategory;
use Clientlix\Mod\Support\Entity\SupportTicket;
use Clientlix\PaginationOptions;
use Clientlix\Validation\Api\RequiredParams;

class Admin extends \Clientlix\Api\AbstractApi
{
    /**
     * Get tickets list.
     *
     * @optional string status - filter tickets by status
     * @optional string date_from - show tickets created since this day. Can be any string parsable by strtotime()
     * @optional string date_to - show tickets created until this day. Can be any string parsable by strtotime()
     */
    public function ticket_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        $repo = $this->getService()->getSupportTicketRepository();
        // Clientlix core patch: pinned tickets first (TicketBulk), on the staff list only.
        $data['bf_pinned_first'] = \Clientlix\Mod\Support\TicketBulk::pinnedIds($this->getDi());
        // Clientlix core patch: `assigned`: me, none, any or a staff id (TicketAssign).
        $data['bf_assigned'] = \Clientlix\Mod\Support\TicketAssign::listFilter($this->getDi(), $data['assigned'] ?? '', $this->ticketFileAdminId());

        // Clientlix core patch: the site filter and each ticket's site name (Clientlix\Site, only with a site module).
        $site = \Clientlix\Site::staffFilter($this->getDi(), $data['site'] ?? null);
        $pager = \Clientlix\Site::filtered($this->getDi(), $site, 'ticket', fn (): array => $this->getDi()['pager']->paginateMappedQuery($repo->getSearchQueryBuilder($data), PaginationOptions::fromArray($data), static fn (SupportTicket $ticket): SupportTicket => $ticket));
        // Clientlix core patch: the page's tickets in a few queries (Support\Service::listToApiArray()).
        $pager['list'] = \Clientlix\Site::named($this->getDi(), 'ticket', $this->getService()->listToApiArray($pager['list'], $this->getIdentity()));

        return $pager;
    }

    /**
     * Return ticket full details.
     */
    #[RequiredParams(['id' => 'Ticket ID is missing'])]
    public function ticket_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        $model = $this->getService()->getTicketById((int) $data['id']);

        return $this->getService()->toApiArray($model, true, $this->getIdentity());
    }

    /**
     * Update ticket details.
     *
     * @optional int $support_helpdesk_id - ticket helpdesk id
     * @optional string $status - ticket status
     * @optional string $subject - ticket subject
     * @optional string $priority - ticket priority: low, medium or high (Clientlix)
     * @optional int $assigned_to - staff member the ticket is assigned to, 0 for nobody (Clientlix)
     */
    #[RequiredParams(['id' => 'Ticket ID is missing'])]
    public function ticket_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $model = $this->getService()->getTicketById((int) $data['id']);

        // Clientlix core patch: tags stripped but no HTML entities stored (Twig escapes on output; "R&D" stayed "R&amp;D").
        if (isset($data['subject'])) {
            $data['subject'] = \Clientlix\Tools::sanitizePlainText($data['subject']);
        }

        $wasClosed = $model->getStatus() === SupportTicket::STATUS_CLOSED;
        $updated = $this->getService()->ticketUpdate($model, $data);
        // Clientlix core patch: staff closing it from the status field ask for feedback too, as a
        // close does (TicketFeedback); an escalation rule's status change does not, as WHMCS.
        if (!$wasClosed && ($data['status'] ?? null) === SupportTicket::STATUS_CLOSED) {
            \Clientlix\Mod\Support\TicketFeedback::afterClose($this->getDi(), (int) $model->getId());
        }

        // Clientlix core patch: assign the ticket, as WHMCS's Flag (TicketAssign).
        if (array_key_exists('assigned_to', $data)) {
            \Clientlix\Mod\Clientlix\Service::ensureTables($this->getDi(), true);
            \Clientlix\Mod\Support\TicketAssign::assign($this->getDi(), (int) $model->getId(), (int) $data['assigned_to'], $this->ticketFileAdminId() ?: null);
        }

        return $updated;
    }

    /**
     * Clientlix: staff members a ticket can be assigned to (TicketAssign), id => name.
     *
     * @return array<int, string>
     */
    public function ticket_assignable_staff($data): array
    {
        $this->checkPermissions('support', 'view');

        return \Clientlix\Mod\Support\TicketAssign::staff($this->getDi());
    }

    /**
     * Clientlix: Support > Ratings & Feedback (TicketFeedback): reply stars and feedback scores
     * by staff member and the latest comments. `period`: 30, 90 (default), 365 or all (days).
     */
    public function ticket_feedback_report($data): array
    {
        $this->checkPermissions('support', 'view');

        return \Clientlix\Mod\Support\TicketFeedback::report($this->getDi(), $data['period'] ?? '90');
    }

    /**
     * Clientlix: network issues, as WHMCS (NetworkIssues.php). The list of a tab: `group` (open,
     * scheduled, resolved; empty: all), `page`, `per_page`; with the tabs' counts.
     */
    public function network_issue_get_list($data): array
    {
        $this->checkPermissions('support', 'view');
        \Clientlix\Mod\Support\NetworkIssues::ensure($this->getDi());

        return \Clientlix\Mod\Support\NetworkIssues::getList($this->getDi(), (string) ($data['group'] ?? ''), (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25))
            + ['counts' => \Clientlix\Mod\Support\NetworkIssues::counts($this->getDi())];
    }

    /** Clientlix: one network issue. `id`. */
    public function network_issue_get($data): array
    {
        $this->checkPermissions('support', 'view');
        \Clientlix\Mod\Support\NetworkIssues::ensure($this->getDi());

        return \Clientlix\Mod\Support\NetworkIssues::get($this->getDi(), (int) ($data['id'] ?? 0));
    }

    /**
     * Clientlix: creates (no `id`) or updates a network issue (NetworkIssues::save() lists the
     * fields); `email` on emails the affected clients. Returns {id, emailed}.
     */
    public function network_issue_save($data): array
    {
        // Clientlix core patch: network issues use Support's declared ticket management permission.
        $this->checkPermissions('support', 'manage_tickets');
        \Clientlix\Mod\Support\NetworkIssues::ensure($this->getDi());

        return \Clientlix\Mod\Support\NetworkIssues::save($this->getDi(), is_array($data) ? $data : [], (int) $this->getIdentity()->id);
    }

    /** Clientlix: deletes a network issue. `id`. */
    public function network_issue_delete($data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');
        \Clientlix\Mod\Support\NetworkIssues::ensure($this->getDi());
        \Clientlix\Mod\Support\NetworkIssues::delete($this->getDi(), (int) ($data['id'] ?? 0));

        return true;
    }

    /** Clientlix: the network issue form's choices: types, priorities, statuses and servers. */
    public function network_issue_options($data): array
    {
        $this->checkPermissions('support', 'view');

        return [
            'types' => \Clientlix\Mod\Support\NetworkIssues::types(),
            'priorities' => \Clientlix\Mod\Support\NetworkIssues::priorities(),
            'statuses' => \Clientlix\Mod\Support\NetworkIssues::statuses(),
            'servers' => \Clientlix\Mod\Support\NetworkIssues::servers($this->getDi()),
        ];
    }

    /**
     * Clientlix: Support settings > Network Status: `network_status` (the feature on or off) and
     * `network_status_public` (the client page without signing in).
     */
    public function network_status_update($data): bool
    {
        $di = $this->getDi();
        $di['mod_service']('extension')->hasManagePermission('mod_support');
        $on = \Clientlix\Tools::normalizeBoolean($data['network_status'] ?? false, false);
        $public = \Clientlix\Tools::normalizeBoolean($data['network_status_public'] ?? false, false);
        $extension = $di['mod_service']('extension');
        $extension->setConfig(array_merge($extension->getConfig('mod_support'), [
            'network_status' => $on ? '1' : '0',
            'network_status_public' => $public ? '1' : '0',
            'ext' => 'mod_support',
        ]));
        $di['logger']->info('Support: network status %s%s', $on ? 'on' : 'off', $on && $public ? ', public' : '');

        return true;
    }

    /**
     * Clientlix: the escalation rules, as WHMCS (TicketEscalation), by name.
     */
    public function escalation_rule_get_list($data): array
    {
        $this->checkPermissions('support', 'view');

        return \Clientlix\Mod\Support\TicketEscalation::rules($this->getDi());
    }

    /**
     * Clientlix: one escalation rule. `id`.
     */
    public function escalation_rule_get($data): array
    {
        $this->checkPermissions('support', 'view');
        \Clientlix\Mod\Clientlix\Service::ensureTables($this->getDi(), true);

        return \Clientlix\Mod\Support\TicketEscalation::get($this->getDi(), (int) ($data['id'] ?? 0));
    }

    /**
     * Clientlix: creates (no `id`) or updates an escalation rule (TicketEscalation::save lists the
     * fields), for staff who may change the Support settings. Returns its id.
     */
    public function escalation_rule_save($data): int
    {
        $this->getDi()['mod_service']('extension')->hasManagePermission('mod_support');
        \Clientlix\Mod\Clientlix\Service::ensureTables($this->getDi(), true);

        return \Clientlix\Mod\Support\TicketEscalation::save($this->getDi(), $data);
    }

    /**
     * Clientlix: deletes an escalation rule. `id`.
     */
    public function escalation_rule_delete($data): bool
    {
        $this->getDi()['mod_service']('extension')->hasManagePermission('mod_support');
        \Clientlix\Mod\Clientlix\Service::ensureTables($this->getDi(), true);
        \Clientlix\Mod\Support\TicketEscalation::delete($this->getDi(), (int) ($data['id'] ?? 0));

        return true;
    }

    /**
     * Update ticket message.
     */
    #[RequiredParams(['id' => 'Ticket message ID is missing', 'content' => 'Ticket message content is missing'])]
    public function ticket_message_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $data['content'] = \Clientlix\Tools::sanitizeMarkdownContent($data['content']);

        $model = $this->getService()->getTicketMessageById((int) $data['id']);

        return $this->getService()->ticketMessageUpdate($model, $data['content'], $this->getIdentity());
    }

    /**
     * Return the edit history of a ticket message, most recent edit first.
     */
    #[RequiredParams(['id' => 'Ticket message ID is missing'])]
    public function ticket_message_history_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        $model = $this->getService()->getTicketMessageById((int) $data['id']);

        return $this->getService()->getMessageHistory($model);
    }

    /**
     * Delete ticket.
     */
    #[RequiredParams(['id' => 'Ticket ID is missing'])]
    public function ticket_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $model = $this->getService()->getTicketById((int) $data['id']);

        return $this->getService()->rm($model);
    }

    /**
     * Add new conversation message to to ticket.
     *
     * @return int - ticket message id
     */
    #[RequiredParams(['id' => 'Ticket ID is missing', 'content' => 'Ticket message content is missing'])]
    public function ticket_reply(array $data): int
    {
        $this->checkPermissions('support', 'manage_tickets');

        $data['content'] = \Clientlix\Tools::sanitizeMarkdownContent($data['content']);

        $ticket = $this->getService()->getTicketById((int) $data['id']);

        return $this->getService()->ticketReply($ticket, $this->getIdentity(), $data['content']);
    }

    /**
     * Close ticket.
     */
    #[RequiredParams(['id' => 'Ticket ID is missing'])]
    public function ticket_close(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $ticket = $this->getService()->getTicketById((int) $data['id']);

        if ($ticket->getStatus() === SupportTicket::STATUS_CLOSED) {
            return true;
        }

        return $this->getService()->closeTicket($ticket, $this->getIdentity());
    }

    /**
     * Method to create open new ticket. Tickets can have tasks assigned to them
     * via optional parameters.
     *
     * @optional string $status - Ticket status. Default - on hold
     *
     * @return int $id - ticket id
     */
    #[RequiredParams(['client_id' => 'Client ID is missing', 'content' => 'Ticket content required', 'subject' => 'Ticket subject required', 'support_helpdesk_id' => 'Ticket support_helpdesk_id is required'])]
    public function ticket_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_tickets');

        $data['content'] = \Clientlix\Tools::sanitizeMarkdownContent($data['content']);

        /** @var \Clientlix\Mod\Support\Repository\HelpdeskRepository $repo */
        $repo = $this->getService()->getHelpdeskRepository();

        $helpdesk = $repo->find((int) $data['support_helpdesk_id']);
        if (!$helpdesk instanceof Helpdesk) {
            throw new \Clientlix\InformationException('Helpdesk invalid');
        }
        // Clientlix core patch: a ticket for a client who does not exist is refused before it is saved.
        $this->getDi()['db']->getExistingModelById('Client', (int) ($data['client_id'] ?? 0), 'Client not found.');

        // Clientlix core patch: the ticket (and its emails) on the site staff chose, one the client may use (Clientlix\Site).
        return \Clientlix\Site::onClientSite($this->getDi(), (int) $data['client_id'], $data['site'] ?? null, fn (): int => $this->getService()->ticketCreateForAdmin((int) $data['client_id'], $helpdesk, $data, $this->getIdentity()));
    }

    /**
     * Action to close all tickets which have not received any replies for a
     * time defined in helpdesk.
     *
     * Run by cron job
     */
    public function batch_ticket_auto_close($data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        // Auto close support tickets
        $expiredArr = $this->getService()->getExpired();

        foreach ($expiredArr as $ticketArr) {
            $ticketModel = $this->getService()->getTicketById((int) $ticketArr['id']);
            if (!$this->getService()->autoClose($ticketModel)) {
                $this->getDi()['logger']->info('Ticket %s was not closed', $ticketModel->getId());
            }
        }

        return true;
    }

    /**
     * Return tickets statuses with counter.
     */
    public function ticket_get_statuses(array $data): array
    {
        $this->checkPermissions('support', 'view');

        if (isset($data['titles'])) {
            return $this->getService()->getStatuses();
        }

        return $this->getService()->counter();
    }

    /**
     * Get helpdesk list.
     */
    public function helpdesk_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\HelpdeskRepository $repo */
        $repo = $this->getService()->getHelpdeskRepository();

        $qb = $repo->getSearchQueryBuilder($data);

        $result = $this->getDi()['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data), $this->getIdentity());
        // Clientlix core patch: which help desks are hidden from clients (HiddenHelpdesks).
        $result['list'] = \Clientlix\Mod\Support\HiddenHelpdesks::withFlags($this->getDi(), $result['list'] ?? []);

        return $result;
    }

    /**
     * Get pairs of helpdesks.
     */
    public function helpdesk_get_pairs(array $data): array
    {
        $this->checkPermissions('support', 'view');

        return $this->getService()->getHelpdeskRepository()->getPairs();
    }

    /**
     * Get helpdesk details.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Help desk ID is missing'])]
    public function helpdesk_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\HelpdeskRepository $repo */
        $repo = $this->getService()->getHelpdeskRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof Helpdesk) {
            throw new \Clientlix\InformationException('Help desk not found');
        }

        // Clientlix core patch: help desk greeting (Clientlix, modules/Clientlix/Service.php).
        $helpdesk = $model->toApiArray($this->getIdentity());
        // Clientlix core patch: the help desk's feedback request (TicketFeedback).
        $helpdesk['feedback_request'] = \Clientlix\Mod\Support\TicketFeedback::helpdeskOn($this->getDi(), (int) $model->getId());
        // Clientlix core patch: whether clients see the help desk (HiddenHelpdesks).
        $helpdesk['hidden'] = \Clientlix\Mod\Support\HiddenHelpdesks::isHidden($this->getDi(), (int) $model->getId());

        return \Clientlix\Mod\Clientlix\Service::withHelpdeskGreeting($this->getDi(), $helpdesk, $this->getIdentity());
    }

    /**
     * Update helpdesk parameters.
     *
     * @optional string $name - helpdesk name
     * @optional string $email - helpdesk email
     * @optional string $can_reopen - flag to enable/disable ability to reopen closed tickets
     * @optional int $close_after - time to wait for reply before auto closing ticket
     * @optional string $signature - helpdesk signature
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Help desk ID is missing'])]
    public function helpdesk_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        /** @var \Clientlix\Mod\Support\Repository\HelpdeskRepository $repo */
        $repo = $this->getService()->getHelpdeskRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof Helpdesk) {
            throw new \Clientlix\InformationException('Help desk not found');
        }

        $updated = $this->getService()->helpdeskUpdate($model, $data);
        // Clientlix core patch: the help desk's name per language (Product/Translations.php), saved with its form.
        if (is_array($data['translations'] ?? null)) {
            \Clientlix\Mod\Product\Translations::save($this->getDi(), 'helpdesk', (int) $model->getId(), $data['translations']);
        }

        return $updated;
    }

    /**
     * Create new helpdesk.
     *
     * @optional string $email - helpdesk email
     * @optional string $can_reopen - flag to enable/disable ability to reopen closed tickets
     * @optional int $close_after - time to wait for reply before auto closing ticket
     * @optional string $signature - helpdesk signature
     *
     * @return int - id
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['name' => 'Help desk title is missing'])]
    public function helpdesk_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        return $this->getService()->helpdeskCreate($data);
    }

    /**
     * Delete helpdesk.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Help desk ID is missing'])]
    public function helpdesk_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        /** @var \Clientlix\Mod\Support\Repository\HelpdeskRepository $repo */
        $repo = $this->getService()->getHelpdeskRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof Helpdesk) {
            throw new \Clientlix\InformationException('Help desk not found');
        }

        $id = (int) $model->getId();
        $removed = $this->getService()->helpdeskRm($model);
        // Clientlix core patch: its names in other languages go with it (Product/Translations.php).
        \Clientlix\Mod\Product\Translations::forget($this->getDi(), 'helpdesk', $id);

        return $removed;
    }

    /**
     * Get list of canned responses.
     */
    public function canned_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseRepository $repo */
        $repo = $this->getService()->getCannedResponseRepository();

        $qb = $repo->getSearchQueryBuilder($data);

        return $this->getDi()['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data));
    }

    /**
     * Get list of canned responses grouped by category.
     */
    public function canned_pairs(): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseRepository $repo */
        $repo = $this->getService()->getCannedResponseRepository();

        return $repo->getGroupedPairs();
    }

    /**
     * Get canned response details.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned reply ID is missing'])]
    public function canned_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseRepository $repo */
        $repo = $this->getService()->getCannedResponseRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponse) {
            throw new \Clientlix\InformationException('Canned reply not found');
        }

        return $model->toApiArray();
    }

    /**
     * Delete canned response.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned reply ID is missing'])]
    public function canned_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_canned');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseRepository $repo */
        $repo = $this->getService()->getCannedResponseRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponse) {
            throw new \Clientlix\InformationException('Canned reply not found');
        }

        return $this->getService()->cannedRm($model);
    }

    /**
     * Create new canned response.
     *
     * @optional string $content - canned response content
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['title' => 'Canned reply title is missing', 'category_id' => 'Canned reply category ID is missing'])]
    public function canned_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_canned');

        $content = $data['content'] ?? null;

        return $this->getService()->cannedCreate($data['title'], (int) $data['category_id'], $content);
    }

    /**
     * Update canned response.
     *
     * @optional string $title - canned response title
     * @optional int $category_id - canned response category id
     * @optional string $content - canned response content
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned reply ID is missing'])]
    public function canned_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_canned');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseRepository $repo */
        $repo = $this->getService()->getCannedResponseRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponse) {
            throw new \Clientlix\InformationException('Canned reply not found');
        }

        return $this->getService()->cannedUpdate($model, $data);
    }

    /**
     * Get canned response pairs.
     */
    public function canned_category_pairs(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseCategoryRepository $repo */
        $repo = $this->getService()->getCannedResponseCategoryRepository();

        return $repo->getPairs();
    }

    /**
     * Get canned response category.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned category ID is missing'])]
    public function canned_category_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseCategoryRepository $repo */
        $repo = $this->getService()->getCannedResponseCategoryRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponseCategory) {
            throw new \Clientlix\InformationException('Canned category not found');
        }

        return $model->toApiArray();
    }

    /**
     * Get canned response category.
     *
     * @optional string $title - new category title
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned category ID is missing'])]
    public function canned_category_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_canned');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseCategoryRepository $repo */
        $repo = $this->getService()->getCannedResponseCategoryRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponseCategory) {
            throw new \Clientlix\InformationException('Canned category not found');
        }

        $title = $data['title'] ?? $model->getTitle();

        return $this->getService()->cannedCategoryUpdate($model, $title);
    }

    /**
     * Delete canned response category.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Canned category ID is missing'])]
    public function canned_category_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_canned');

        /** @var \Clientlix\Mod\Support\Repository\CannedResponseCategoryRepository $repo */
        $repo = $this->getService()->getCannedResponseCategoryRepository();

        $model = $repo->find((int) $data['id']);
        if (!$model instanceof CannedResponseCategory) {
            throw new \Clientlix\InformationException('Canned category not found');
        }

        return $this->getService()->cannedCategoryRm($model);
    }

    /**
     * Create canned response category.
     *
     * @return int - new category id
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['title' => 'Canned category title is missing'])]
    public function canned_category_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_canned');

        return $this->getService()->cannedCategoryCreate($data['title']);
    }

    /**
     * Add note to support ticket.
     *
     * @return int - new note id
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['ticket_id' => 'ticket_ID is missing', 'note' => 'Note is missing'])]
    public function note_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_tickets');

        $ticket = $this->getService()->getTicketById((int) $data['ticket_id']);

        return $this->getService()->noteCreate($ticket, $this->getIdentity(), $data['note']);
    }

    /**
     * Delete note from support ticket.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Note ID is missing'])]
    public function note_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $model = $this->getService()->getTicketNoteById((int) $data['id']);

        return $this->getService()->noteRm($model);
    }

    /**
     * Set support ticket related task to completed.
     *
     * @throws \Clientlix\Exception
     */
    #[RequiredParams(['id' => 'Ticket ID is missing'])]
    public function task_complete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        $model = $this->getService()->getTicketById((int) $data['id']);
        // Clientlix core patch: a domain request ticket also stores the domain's values (Servicedomain/DomainTickets.php).
        if ($model->getRelTask() === \Clientlix\Mod\Servicedomain\DomainTickets::TASK) {
            $this->checkPermissions('servicedomain', 'manage_domains');
        }

        return $this->getService()->ticketTaskComplete($model, $this->getIdentity());
    }

    /**
     * Deletes tickets with given IDs.
     */
    #[RequiredParams(['ids' => 'IDs were not passed'])]
    public function batch_delete($data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');

        foreach ($data['ids'] as $id) {
            $this->ticket_delete(['id' => $id]);
        }

        return true;
    }

    /*
     * Support Knowledge Base.
     */
    /**
     * Get paginated list of knowledge base articles.
     */
    public function kb_article_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        $status = $data['status'] ?? null;
        $search = $data['search'] ?? null;
        $cat = $data['kb_article_category_id'] ?? $data['cat'] ?? null;

        /** @var \Clientlix\Mod\Support\Repository\KbArticleRepository $repo */
        $repo = $this->getService()->getKbArticleRepository();

        $qb = $repo->getSearchQueryBuilder($status, $search, $cat);

        return $this->getDi()['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data), $this->getIdentity());
    }

    /**
     * Get knowledge base article.
     */
    #[RequiredParams(['id' => 'Article ID was not passed'])]
    public function kb_article_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleRepository $repo */
        $repo = $this->getService()->getKbArticleRepository();

        $article = $repo->find((int) $data['id']);

        if (!$article instanceof KbArticle) {
            throw new \Clientlix\InformationException('Article not found');
        }

        return $article->toApiArray($this->getIdentity(), includeContent: true);
    }

    /**
     * Create new knowledge base article.
     *
     * @optional string $status - knowledge base article status
     * @optional string $content - knowledge base article content
     */
    #[RequiredParams(['kb_article_category_id' => 'Article category ID was not passed', 'title' => 'Article title not passed'])]
    public function kb_article_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_kb');

        $articleCategoryId = (int) $data['kb_article_category_id'];
        $status = $data['status'] ?? KbArticle::DRAFT;

        $title = \Clientlix\Tools::sanitizePlainText($data['title']);
        $content = isset($data['content']) ? \Clientlix\Tools::sanitizeMarkdownContent($data['content']) : null;

        return $this->getService()->kbCreateArticle($articleCategoryId, $title, $status, $content);
    }

    /**
     * Update knowledge base article.
     *
     * @optional string $title - knowledge base article title
     * @optional int $kb_article_category_id - knowledge base category ID
     * @optional string $slug - knowledge base article slug
     * @optional string $status - knowledge base article status
     * @optional string $content - knowledge base article content
     * @optional int $views - knowledge base article views counter
     */
    #[RequiredParams(['id' => 'Article ID was not passed'])]
    public function kb_article_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_kb');

        $articleCategoryId = isset($data['kb_article_category_id']) ? (int) $data['kb_article_category_id'] : null;
        $title = isset($data['title']) ? \Clientlix\Tools::sanitizePlainText($data['title']) : null;
        $slug = $data['slug'] ?? null;
        $status = $data['status'] ?? null;
        $content = isset($data['content']) ? \Clientlix\Tools::sanitizeMarkdownContent($data['content']) : null;
        $views = isset($data['views']) ? (int) $data['views'] : null;

        return $this->getService()->kbUpdateArticle((int) $data['id'], $articleCategoryId, $title, $slug, $status, $content, $views);
    }

    /**
     * Delete knowledge base article.
     */
    #[RequiredParams(['id' => 'Article ID was not passed'])]
    public function kb_article_delete($data): bool
    {
        $this->checkPermissions('support', 'manage_kb');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleRepository $repo */
        $repo = $this->getService()->getKbArticleRepository();

        $article = $repo->find((int) $data['id']);

        if (!$article instanceof KbArticle) {
            throw new \Clientlix\InformationException('Article not found');
        }

        $this->getService()->kbRm($article);

        return true;
    }

    /**
     * Get paginated list of knowledge base categories.
     */
    public function kb_category_get_list(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleCategoryRepository $repo */
        $repo = $this->getService()->getKbArticleCategoryRepository();

        $qb = $repo->getSearchQueryBuilder($data);

        $result = $this->getDi()['pager']->paginateDoctrineQuery($qb, PaginationOptions::fromArray($data), $this->getIdentity(), $data['q'] ?? null);
        // Clientlix core patch: which categories are hidden from clients (HiddenKbCategories).
        $result['list'] = \Clientlix\Mod\Support\HiddenKbCategories::withFlags($this->getDi(), $result['list'] ?? []);

        return $result;
    }

    /**
     * Get knowledge base category.
     */
    #[RequiredParams(['id' => 'Category ID was not passed'])]
    public function kb_category_get(array $data): array
    {
        $this->checkPermissions('support', 'view');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleCategoryRepository $repo */
        $repo = $this->getService()->getKbArticleCategoryRepository();

        $cat = $repo->find((int) $data['id']);

        if (!$cat instanceof KbArticleCategory) {
            throw new \Clientlix\InformationException('Article Category not found');
        }

        // Clientlix core patch: whether clients see the category (HiddenKbCategories).
        return $cat->toApiArray($this->getIdentity()) + ['hidden' => \Clientlix\Mod\Support\HiddenKbCategories::isHidden($this->getDi(), $cat->getId())];
    }

    /**
     * Create new knowledge base category.
     *
     * @optional string $description - knowledge base category description
     */
    #[RequiredParams(['title' => 'Category title not passed'])]
    public function kb_category_create(array $data): int
    {
        $this->checkPermissions('support', 'manage_kb');

        $title = $data['title'];
        $description = $data['description'] ?? null;

        return $this->getService()->kbCreateCategory($title, $description);
    }

    /**
     * Update knowledge base category.
     *
     * @optional string $title - knowledge base category title
     * @optional string $slug  - knowledge base category slug
     * @optional string $description - knowledge base category description
     */
    #[RequiredParams(['id' => 'Category ID was not passed'])]
    public function kb_category_update(array $data): bool
    {
        $this->checkPermissions('support', 'manage_kb');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleCategoryRepository $repo */
        $repo = $this->getService()->getKbArticleCategoryRepository();

        $cat = $repo->find((int) $data['id']);

        if (!$cat instanceof KbArticleCategory) {
            throw new \Clientlix\InformationException('Article Category not found');
        }

        $title = $data['title'] ?? null;
        $slug = $data['slug'] ?? null;
        $description = $data['description'] ?? null;

        $updated = $this->getService()->kbUpdateCategory($cat, $title, $slug, $description);
        // Clientlix core patch: the category's "Hidden from clients", as WHMCS (HiddenKbCategories).
        if (array_key_exists('hidden', $data)) {
            \Clientlix\Mod\Support\HiddenKbCategories::save($this->getDi(), (int) $cat->getId(), $data['hidden']);
        }

        return $updated;
    }

    /**
     * Delete knowledge base category.
     */
    #[RequiredParams(['id' => 'Category ID was not passed'])]
    public function kb_category_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_kb');

        /** @var \Clientlix\Mod\Support\Repository\KbArticleCategoryRepository $repo */
        $repo = $this->getService()->getKbArticleCategoryRepository();

        $cat = $repo->find((int) $data['id']);

        if (!$cat instanceof KbArticleCategory) {
            throw new \Clientlix\InformationException('Category not found');
        }

        $id = (int) $cat->getId();
        $removed = $this->getService()->kbCategoryRm($cat);
        // Clientlix core patch: and whether it was hidden from clients (HiddenKbCategories).
        \Clientlix\Mod\Support\HiddenKbCategories::forget($this->getDi(), $id);

        return $removed;
    }

    /**
     * Get knowledge base categories id, title pairs.
     */
    public function kb_category_get_pairs(array $data): array
    {
        $this->checkPermissions('support', 'view');

        return $this->getService()->getKbArticleCategoryRepository()->getPairs();
    }

    /**
     * Clientlix: attaches a file (multipart field "file") to the staff reply about to be sent on
     * ticket `ticket_id`. Returns {id, name, size, size_label} (TicketFiles.php).
     */
    public function ticket_file_upload($data): array
    {
        $this->checkPermissions('support', 'manage_tickets');
        $di = $this->getDi();

        return \Clientlix\Mod\Support\TicketFiles::uploadForStaff($di, $this->ticketFileAdminId(), (int) ($data['ticket_id'] ?? 0), $di['request']->files->get('file'));
    }

    /**
     * Clientlix: throws away a file uploaded for a reply and not sent (`id`).
     */
    public function ticket_file_discard($data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');
        \Clientlix\Mod\Support\TicketFiles::discard($this->getDi(), (string) ($data['id'] ?? ''), 'admin', $this->ticketFileAdminId());

        return true;
    }

    /**
     * Clientlix: removes a sent ticket file (`id`): the file is deleted, the message shows it was
     * removed.
     */
    public function ticket_file_remove($data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');
        $identity = $this->getIdentity();
        \Clientlix\Mod\Support\TicketFiles::remove($this->getDi(), (string) ($data['id'] ?? ''), $identity instanceof \Model_Admin ? (int) $identity->id : null);

        return true;
    }

    // Clientlix core patch: opening ticket secrets needs its own permission and an audit event.
    #[RequiredParams(['ticket_id' => 'Ticket ID was not passed'])]
    public function ticket_secret_list(array $data): array
    {
        $this->checkPermissions('support', 'view');
        $di = $this->getDi();
        $result = \Clientlix\Mod\Support\TicketSecrets::listForTicket($di, (int) $data['ticket_id']);
        $result['can_open'] = $di['mod_service']('Staff')->hasPermission($this->getIdentity(), 'support', 'open_secrets');
        $result['can_delete'] = $di['mod_service']('Staff')->hasPermission($this->getIdentity(), 'support', 'manage_tickets');

        return $result;
    }

    #[RequiredParams(['id' => 'Secret ID was not passed'])]
    public function ticket_secret_open(array $data): array
    {
        $this->checkPermissions('support', 'open_secrets');

        return \Clientlix\Mod\Support\TicketSecrets::openForStaff($this->getDi(), (int) $data['id'], (int) $this->getIdentity()->id);
    }

    #[RequiredParams(['id' => 'Secret ID was not passed'])]
    public function ticket_secret_delete(array $data): bool
    {
        $this->checkPermissions('support', 'manage_tickets');
        \Clientlix\Mod\Support\TicketSecrets::delete($this->getDi(), (int) $data['id'], (int) $this->getIdentity()->id, null);

        return true;
    }

    /**
     * Clientlix: saves how many days sent ticket files are kept (`ticket_files_days`, 0: kept),
     * on the Support settings page.
     */
    public function ticket_files_update($data): bool
    {
        $di = $this->getDi();
        $di['mod_service']('extension')->hasManagePermission('mod_support');

        $days = trim((string) ($data['ticket_files_days'] ?? ''));
        if (!ctype_digit($days) || (int) $days > 3650) {
            throw new \Clientlix\InformationException('Keep ticket files for 0 to 3650 days (0: keep them).');
        }
        $extension = $di['mod_service']('extension');
        $extension->setConfig(array_merge($extension->getConfig('mod_support'), ['ticket_files_days' => (string) (int) $days, 'ext' => 'mod_support']));
        $di['logger']->info('Support: ticket files are kept for %s days', (int) $days);

        return true;
    }

    /**
     * Clientlix: a help desk's mailbox for ticket email import (MailImport); the password only as
     * `has_password`.
     */
    #[RequiredParams(['helpdesk_id' => 'Help desk ID was not passed'])]
    public function mail_mailbox_get($data): array
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        return \Clientlix\Mod\Support\MailImport::mailboxForStaff($this->getDi(), (int) $data['helpdesk_id']);
    }

    /**
     * Clientlix: saves a help desk's mailbox (`enabled`, `host`, `port`, `encryption` ssl|tls|none,
     * `verify_tls`, `username`, `password` (empty keeps the saved one), `folder`, `clients_only`,
     * `replies_only`, `max_per_run`).
     */
    #[RequiredParams(['helpdesk_id' => 'Help desk ID was not passed'])]
    public function mail_mailbox_update($data): bool
    {
        $this->checkPermissions('support', 'manage_helpdesk');
        \Clientlix\Mod\Support\MailImport::saveMailbox($this->getDi(), (int) $data['helpdesk_id'], $data);
        $this->getDi()['logger']->info('Support: updated the email import mailbox of help desk #%s', (int) $data['helpdesk_id']);

        return true;
    }

    /** Clientlix: connects with a help desk's saved mailbox; returns how many emails wait. */
    #[RequiredParams(['helpdesk_id' => 'Help desk ID was not passed'])]
    public function mail_mailbox_test($data): int
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        return \Clientlix\Mod\Support\MailImport::test($this->getDi(), (int) $data['helpdesk_id']);
    }

    /** Clientlix: reads the enabled mailboxes now, as the cron does; returns emails handled. */
    public function mail_import_run(): int
    {
        $this->checkPermissions('support', 'manage_helpdesk');

        return array_sum(\Clientlix\Mod\Support\MailImport::run($this->getDi()));
    }

    /** Clientlix: saves the ticket email import settings (Support settings page). */
    public function mail_settings_update($data): bool
    {
        $di = $this->getDi();
        $di['mod_service']('extension')->hasManagePermission('mod_support');
        \Clientlix\Mod\Support\MailImport::saveSettings($di, $data);
        $di['logger']->info('Support: updated the email import settings');

        return true;
    }

    /**
     * Clientlix: the email import log (`filter`: all, imported or not_imported; `page`,
     * `per_page`).
     */
    public function mail_log_get_list($data): array
    {
        $this->checkPermissions('support', 'view');

        return \Clientlix\Mod\Support\MailImport::getLog($this->getDi(), (string) ($data['filter'] ?? 'all'), (int) ($data['page'] ?? 1), (int) ($data['per_page'] ?? 25));
    }

    /** Clientlix: imports a logged email the checks refused (WHMCS's "Ignore Error and Import"). */
    #[RequiredParams(['id' => 'Log entry ID was not passed'])]
    public function mail_log_import($data): array
    {
        $this->checkPermissions('support', 'manage_tickets');

        return \Clientlix\Mod\Support\MailImport::importAnyway($this->getDi(), (int) $data['id'], $this->ticketFileAdminId());
    }

    /**
     * Clientlix: merges tickets into the oldest, as WHMCS (TicketMerge). `ids`: two or more
     * ticket ids (a list, or text such as "12, 15"), plus `id` when given (the ticket page's
     * "merge with"); optional `subject` for the merged ticket (default: its subject with
     * " [MERGED]"). Returns the merged ticket's id.
     */
    #[RequiredParams(['ids' => 'Select the tickets to merge'])]
    public function ticket_merge($data): int
    {
        $this->checkPermissions('support', 'manage_tickets');
        $di = $this->getDi();

        $ids = is_array($data['ids']) ? $data['ids'] : (preg_split('/[\s,#]+/', (string) $data['ids'], -1, PREG_SPLIT_NO_EMPTY) ?: []);
        if (isset($data['id']) && !is_array($data['id'])) {
            $ids[] = (string) $data['id'];
        }
        $subject = isset($data['subject']) && is_string($data['subject']) ? \Clientlix\Tools::sanitizePlainText($data['subject']) : null;
        \Clientlix\Mod\Clientlix\Service::ensureTables($di, true);
        $result = \Clientlix\Mod\Support\TicketMerge::merge($di, $ids, $subject, $this->ticketFileAdminId());

        $di['events_manager']->fire(['event' => 'onAfterAdminTicketMerge', 'params' => ['id' => $result['id'], 'merged_ids' => $result['merged']]]);
        $di['logger']->info('Merged tickets #%s into ticket #%s', implode(', #', $result['merged']), $result['id']);

        return $result['id'];
    }

    /**
     * Clientlix: pins tickets to the top of the staff ticket list, as WHMCS (TicketBulk). `ids`:
     * ticket ids. Returns how many are pinned.
     */
    #[RequiredParams(['ids' => 'Select the tickets'])]
    public function batch_ticket_pin($data): int
    {
        $this->checkPermissions('support', 'manage_tickets');
        $di = $this->getDi();
        \Clientlix\Mod\Clientlix\Service::ensureTables($di, true);
        $ids = \Clientlix\Mod\Support\TicketBulk::ids($data['ids']);

        return \Clientlix\Mod\Support\TicketBulk::pin($di, $ids, $this->ticketFileAdminId() ?: null);
    }

    /**
     * Clientlix: unpins tickets (TicketBulk). Returns how many were pinned.
     */
    #[RequiredParams(['ids' => 'Select the tickets'])]
    public function batch_ticket_unpin($data): int
    {
        $this->checkPermissions('support', 'manage_tickets');
        $di = $this->getDi();
        \Clientlix\Mod\Clientlix\Service::ensureTables($di, true);

        return \Clientlix\Mod\Support\TicketBulk::unpin($di, \Clientlix\Mod\Support\TicketBulk::ids($data['ids']));
    }

    /**
     * Clientlix: the pinned tickets' ids, newest first (the ticket list marks them).
     *
     * @return list<int>
     */
    public function ticket_pinned_ids($data): array
    {
        $this->checkPermissions('support', 'view');

        return \Clientlix\Mod\Support\TicketBulk::pinnedIds($this->getDi());
    }

    /**
     * Clientlix: closes tickets, as each ticket's Close (TicketBulk). Returns how many were closed.
     */
    #[RequiredParams(['ids' => 'Select the tickets'])]
    public function batch_ticket_close($data): int
    {
        $this->checkPermissions('support', 'manage_tickets');
        $closed = 0;
        foreach (\Clientlix\Mod\Support\TicketBulk::ids($data['ids']) as $id) {
            $ticket = $this->getService()->getTicketById($id);
            if ($ticket->getStatus() !== SupportTicket::STATUS_CLOSED) {
                $this->getService()->closeTicket($ticket, $this->getIdentity());
                ++$closed;
            }
        }

        return $closed;
    }

    /**
     * Clientlix: WHMCS "Block Sender & Delete": the tickets' senders go on the email import's
     * blocked senders list, then the tickets are deleted. Returns the addresses added.
     *
     * @return list<string>
     */
    #[RequiredParams(['ids' => 'Select the tickets'])]
    public function batch_block_delete($data): array
    {
        $this->checkPermissions('support', 'manage_tickets');
        $di = $this->getDi();
        // It changes the email import's blocked senders list, a Support setting.
        $di['mod_service']('extension')->hasManagePermission('mod_support');
        $ids = \Clientlix\Mod\Support\TicketBulk::ids($data['ids']);
        $tickets = array_map(fn (int $id): SupportTicket => $this->getService()->getTicketById($id), $ids);
        $added = \Clientlix\Mod\Support\MailImport::blockSenders($di, \Clientlix\Mod\Support\TicketBulk::senders($di, $ids));
        foreach ($tickets as $ticket) {
            $this->getService()->rm($ticket);
        }
        \Clientlix\Mod\Support\TicketBulk::sweep($di);
        \Clientlix\Mod\Support\TicketAssign::sweep($di);
        \Clientlix\Mod\Support\TicketFeedback::sweep($di);
        $di['logger']->info('Blocked %s and deleted tickets #%s', $added === [] ? 'no new sender' : implode(', ', $added), implode(', #', $ids));

        return array_values($added);
    }

    /** The signed-in staff member's id (0 when none) for ticket files. */
    private function ticketFileAdminId(): int
    {
        $identity = $this->getIdentity();

        return $identity instanceof \Model_Admin ? (int) $identity->id : 0;
    }
}
