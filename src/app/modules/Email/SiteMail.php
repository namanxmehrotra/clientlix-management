<?php

declare(strict_types=1);

namespace Clientlix\Mod\Email;

use Clientlix\Site;

/**
 * Clientlix: how a client's email looks and leaves on the site it is built for (Clientlix\Site). The site's
 * sender and company values come from its identity (Site::presentation(): `from_email`, `from_name`, `company`; the
 * company values reach the templates through System\Service::getCompany(), and the site's `signature` comes before
 * the Email settings' one). The site module may also offer, as optional capabilities (Site::capability()), on its Service:
 * - mailTemplate(Site $site, string $code, string $locale): ?array, the site's own version of the template with
 *   action code `$code` in language `$locale`: `subject` and `content`, Twig rendered as the template's own text (the
 *   same sandbox, variables and layout); one that fails to render sends the core's text, logged;
 * - mailTransport(Site $site): ?string, a mailer DSN (as the Email settings' Custom transport, with its rules) that
 *   the site's emails leave through, asked when each email is sent;
 * - mailHeaders(Site $site): ?array, optional reply_to (address or null) and bcc (list of addresses). An omitted
 *   field inherits the Email setting; null Reply-To or an empty Bcc list clears that header. A message's own
 *   Reply-To wins, and sign-in mail never gets Bcc.
 * Null, a missing method or an empty value keeps the core's own. Only a non-primary site is asked: the primary site,
 * staff emails (built on the primary site), and an email queued with a null site use the Email settings.
 * A non-null stored site must resolve before either hook is used. A failed lookup or an invalid hook answer fails
 * the email so queued delivery can be tried again.
 */
final class SiteMail
{
    /**
     * The sender of the site the email is built on (Site::current()), [] on the primary site: its `from_email`, else
     * its company email, and its `from_name`, else its company name, before the Email settings' sender.
     *
     * @return array{from_email?: string, from_name?: string}
     */
    public static function presentation(\Pimple\Container $di): array
    {
        $own = Site::presentation($di);
        $sender = array_filter([
            'from_email' => $own['from_email'] ?? $own['company']['email'] ?? null,
            'from_name' => $own['from_name'] ?? $own['company']['name'] ?? null,
        ], static fn (?string $value): bool => $value !== null && $value !== '');
        if (isset($sender['from_email']) && filter_var($sender['from_email'], FILTER_VALIDATE_EMAIL) === false) {
            throw new \UnexpectedValueException(sprintf('The site %s answered sitePresentation with a sender that is not an address', Site::current($di)->key));
        }

        return $sender;
    }

    /**
     * The site's own subject and content of template `$code` in `$locale`, or null for the core's text.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function template(\Pimple\Container $di, string $code, string $locale): ?array
    {
        $site = Site::current($di);
        if ($site->key === null) {
            return null;
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $answer = Site::capability($di, $site->key, 'mailTemplate')?->mailTemplate($site, $code, $locale);
        if ($answer === null) {
            return null;
        }
        if (!is_array($answer) || !is_string($answer['subject'] ?? null) || !is_string($answer['content'] ?? null)) {
            throw new \UnexpectedValueException(sprintf('The site %s answered mailTemplate for %s with values that are not valid', $site->key, $code));
        }

        return [$answer['subject'], $answer['content']];
    }

    /** The site of a queued email, or the current site for immediate delivery. */
    public static function deliverySite(\Pimple\Container $di, ?int $queueId): Site
    {
        return $queueId === null ? Site::current($di) : Site::forRecordStrict($di, 'email_queue', $queueId);
    }

    /** The Email settings with the resolved site's transport, when supplied. */
    public static function transport(\Pimple\Container $di, ?int $queueId, array $settings, ?Site $site = null): array
    {
        $site ??= self::deliverySite($di, $queueId);
        if ($site->key === null) {
            return $settings;
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $dsn = Site::capability($di, $site->key, 'mailTransport')?->mailTransport($site);
        if ($dsn === null || $dsn === '') {
            return $settings;
        }
        if (!is_string($dsn)) {
            throw new \UnexpectedValueException(sprintf('The site %s answered mailTransport with a value that is not a mailer DSN', $site->key));
        }

        return ['mailer' => 'custom', 'custom_dsn' => $dsn] + $settings;
    }

    /** @return array{reply_to?: string|null, bcc?: list<string>} */
    public static function headers(\Pimple\Container $di, Site $site): array
    {
        if ($site->key === null) {
            return [];
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $headers = Site::capability($di, $site->key, 'mailHeaders')?->mailHeaders($site);
        if ($headers === null) {
            return [];
        }

        $address = static fn (mixed $value): bool => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
        if (!is_array($headers) || array_diff_key($headers, ['reply_to' => true, 'bcc' => true]) !== []
            || (isset($headers['reply_to']) && !$address($headers['reply_to']))
            || (array_key_exists('bcc', $headers) && (!is_array($headers['bcc']) || !array_is_list($headers['bcc']) || array_filter($headers['bcc'], $address) !== $headers['bcc']))) {
            throw new \UnexpectedValueException(sprintf(\__trans('The site %s returned invalid mail headers.'), $site->key));
        }

        return $headers;
    }
}
