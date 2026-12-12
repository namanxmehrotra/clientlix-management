<?php

declare(strict_types=1);

namespace Clientlix;

use Clientlix\Doctrine\RowLock;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Clientlix: the document numbers of a site (Site). A site module may give its sites their own number series: its
 * Service has numberSeries(string $key): ?\Clientlix\NumberSeries, asked (Site::capability()) with its own identifier
 * of the site (the stored key without "<module>/") each time a document of that site is numbered: a new invoice (staff,
 * checkout, renewal, Add funds, Mass Pay), an invoice that becomes paid, a refund invoice, a credit note, a new quote.
 * null: that site uses the core's settings (Invoice settings), as the primary site always does (it is never asked) and
 * every record while its module is switched off. An exception, or a series that of() refuses, stops the document being
 * made: a document of one site is never numbered in another site's series. A payment is never refused for its number:
 * the invoice then keeps the number it has, as does a site's invoice paid while its module is switched off.
 *
 * The module gives each prefix and the next number it wants; the core issues the number. Each prefix has one counter
 * (table invoice_number_counter), whatever site or document uses it, so two series with one prefix never print the same
 * number. A counter starts at the next number given and is raised to it when that is higher, never lowered, so a number
 * is never issued twice. A prefix is 1 to 50 letters, digits, dots, dashes or underscores, does not end in a digit (Q1
 * with 5 and Q with 15 would both print Q15), and differs (ignoring case) from the core's invoice, paid invoice and
 * credit note prefixes; a next number is from 1 to PHP_INT_MAX - 1.
 * - invoice, invoiceNext: a new invoice;
 * - paid, paidNext: an invoice when it becomes paid (Invoice\Service::markAsPaid(): once; a part payment or a second
 *   notice of the same payment numbers nothing) takes the paid prefix and the next paid number; paidNext null (only
 *   with the invoice prefix as the paid prefix: another prefix would print the invoice counter's numbers, which another
 *   series or the core may print under it too) keeps its number, and its prefix too when another counter issued it
 *   (before the site had this series). A refund invoice (refunds as negative invoices) takes
 *   the paid series too, or with paidNext null the next invoice number;
 * - creditNote, creditNoteNext: a credit note (refunds as credit notes, a downgrade's credit);
 * - quote, quoteNext: a new quote; its number is kept on it (invoice_quote.serie and nr) and shown wherever the quote's
 *   number is. A quote numbered by the core shows its id.
 * A number is taken in the transaction that saves it on its document, so a document that is not saved gives it back.
 * The invoice number padding (Invoice settings) applies to every invoice number.
 */
final readonly class NumberSeries
{
    public function __construct(
        public string $invoice,
        public int $invoiceNext,
        public string $paid,
        public ?int $paidNext,
        public string $creditNote,
        public int $creditNoteNext,
        public string $quote,
        public int $quoteNext,
    ) {
    }

    /**
     * The series of the site of a record (a Site::RECORDS type), or null: the core's settings.
     *
     * @throws Exception when the site's module answers with a series that is not valid
     */
    public static function of(\Pimple\Container $di, string $type, int $id): ?self
    {
        $key = Site::storedKey($di, $type, $id);
        if ($key === null) {
            return null;
        }
        // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
        $series = Site::capability($di, $key, 'numberSeries')?->numberSeries(explode('/', $key, 2)[1] ?? '');
        if ($series === null) {
            return null;
        }
        $system = $di['mod_service']('system');
        // A prefix of the core's settings would print the primary site's numbers again.
        $core = array_map(strtolower(...), [(string) $system->getParamValue('invoice_series'), (string) $system->getParamValue('invoice_series_paid'), (string) $system->getParamValue('invoice_cn_series', 'CN-')]);
        $valid = $series instanceof self && ($series->paidNext !== null || $series->paid === $series->invoice);
        foreach ($valid ? [[$series->invoice, $series->invoiceNext], [$series->paid, $series->paidNext ?? 1], [$series->creditNote, $series->creditNoteNext], [$series->quote, $series->quoteNext]] : [] as [$prefix, $next]) {
            $valid = $valid && preg_match('/^[A-Za-z0-9._-]{0,49}[A-Za-z._-]\z/', $prefix) === 1 && !in_array(strtolower($prefix), $core, true) && $next >= 1 && $next < PHP_INT_MAX;
        }
        if (!$valid) {
            throw new Exception('The number series of the site :site is not valid.', [':site' => $key]);
        }

        return $series;
    }

    /** Takes the next number of `$prefix`'s counter (`$next` when that is higher), in the caller's transaction. */
    public static function take(Connection $db, string $prefix, int $next): int
    {
        return $db->transactional(static function (Connection $db) use ($prefix, $next): int {
            $now = date('Y-m-d H:i:s');
            // A new prefix's row is made before the row lock is taken: two first numbers then wait on the insert, where
            // two locking reads of a missing row would deadlock on their gap locks. shortcut: three first numbers of a new
            // prefix at the same moment can still fail one with a deadlock error (never a number twice); seed the row
            // ahead if that ever shows up.
            if ($db->fetchOne('SELECT 1 FROM invoice_number_counter WHERE prefix = ?', [$prefix]) === false) {
                try {
                    $db->insert('invoice_number_counter', ['prefix' => $prefix, 'next_nr' => $next, 'updated_at' => $now]);
                } catch (UniqueConstraintViolationException) {
                    // Another request made it first: its row is used.
                }
            }
            $nr = max((int) $db->fetchOne('SELECT next_nr FROM invoice_number_counter WHERE prefix = ?' . RowLock::suffix($db), [$prefix]), $next);
            if ($nr >= PHP_INT_MAX) {
                throw new Exception('The number series :prefix has no numbers left.', [':prefix' => $prefix]);
            }
            $db->update('invoice_number_counter', ['next_nr' => $nr + 1, 'updated_at' => $now], ['prefix' => $prefix]);

            return $nr;
        });
    }
}
