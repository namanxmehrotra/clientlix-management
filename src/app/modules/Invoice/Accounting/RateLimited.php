<?php

declare(strict_types=1);

/**
 * Clientlix: the accounting program answered HTTP 429, or cannot be used now ($outage: not reachable, a server
 * error, the access refused or the connection ended). The sync stops the run without counting a try against the
 * records and waits $retryAfter seconds (Sync.php).
 */

namespace Clientlix\Mod\Invoice\Accounting;

final class RateLimited extends \Clientlix\InformationException
{
    public function __construct(public readonly int $retryAfter, string $program, public readonly ?\Throwable $outage = null)
    {
        parent::__construct($outage?->getMessage() ?? ':program asked Clientlix to wait :seconds seconds before sending more.', $outage === null ? [':program' => $program, ':seconds' => $retryAfter] : null);
    }
}
