<?php

declare(strict_types=1);
/**
 * Copyright 2022-2025 FOSSBilling
 * SPDX-License-Identifier: Apache-2.0.
 *
 * @copyright FOSSBilling (https://www.fossbilling.org)
 * @license http://www.apache.org/licenses/LICENSE-2.0 Apache-2.0
 */

namespace Clientlix\Mod\Invoice;

use Clientlix\InjectionAwareInterface;

class ServiceTax implements InjectionAwareInterface
{
    protected ?\Pimple\Container $di = null;

    public function setDi(\Pimple\Container $di): void
    {
        $this->di = $di;
    }

    public function getDi(): ?\Pimple\Container
    {
        return $this->di;
    }

    public function getTaxRateForClient(\Model_Client $model, &$title = null)
    {
        $clientService = $this->di['mod_service']('client');
        if (!$clientService->isClientTaxable($model)) {
            return 0;
        }

        return $this->getLocationTaxRate($model, $title);
    }

    /**
     * Clientlix: the rate of the client's location, also for a client exempt from tax (prices that include tax are
     * reduced by it for them, Invoice\Service::applyInclusiveTax()).
     */
    public function getLocationTaxRate(\Model_Client $model, &$title = null)
    {
        // Clientlix core patch: a site's own tax rules replace the installation's, in the same order (siteSettings()).
        $settings = self::siteSettings($this->di, (int) $model->id);
        if ($settings !== null) {
            $rule = self::ruleFor($settings['rules'], $model->country, $model->state);
            if ($rule === null) {
                return 0;
            }
            $title = $rule['name'];

            return $rule['rate'];
        }

        // Clientlix: with GST on, the GST rate and its split replace the tax rules (Gst.php).
        if (Gst::enabled($this->di)) {
            return Gst::rateFor($this->di, $model, $title);
        }

        $tax = $this->di['db']->findOne('Tax', 'state = ? and country = ?', [$model->state, $model->country]);
        // find rate which matches clients country and state

        if ($tax instanceof \Model_Tax) {
            $title = $tax->name;

            return $tax->taxrate;
        }

        // find rate which matches clients country
        // Clientlix core patch: only a rule for the whole country (no state); a state's rule is not charged in other states.
        $tax = $this->di['db']->findOne('Tax', 'country = ? and (state is NULL or state = "")', [$model->country]);
        if ($tax instanceof \Model_Tax) {
            $title = $tax->name;

            return $tax->taxrate;
        }

        // find global rate
        $tax = $this->di['db']->findOne('Tax', '(state is NULL or state = "") and (country is null or country = "")');
        if ($tax instanceof \Model_Tax) {
            $title = $tax->name;

            return $tax->taxrate;
        }

        return 0;
    }

    /**
     * Clientlix: the tax policy of the site that work for client `$clientId` (0: none, a prospect) is on
     * (Site::forNew(), strict; inside Site::on() the record's). A site module may offer taxSettings(Site $site): ?array
     * with `enabled` and `inclusive` (bool, as "Enable tax" and "Prices include tax" in the Tax settings) and `rules`: a
     * list of `name`, `rate` (0 to 100), `country` and `state` (empty or null: every one), found as the installation's
     * rules are (ruleFor()); an empty list is no rules. Null keeps the installation's settings and rules. A failed or
     * invalid answer, or a site its module cannot serve now (lapsed, retired), stops the calculation: another site's
     * rules are never used. Saved invoices and quotes keep their saved rate and name.
     *
     * @return array{enabled: bool, inclusive: bool, rules: list<array{name: string, rate: int|float|string, country: ?string, state: ?string}>}|null
     */
    public static function siteSettings(\Pimple\Container $di, int $clientId): ?array
    {
        try {
            // Strict: the work of a site that cannot be served now (a lapsed or retired one) is never taxed by another's rules.
            $site = \Clientlix\Site::forNew($di, $clientId, true);
            // @phpstan-ignore method.notFound (capability() returns only a service that has the method)
            $answer = \Clientlix\Site::capability($di, $site->key, 'taxSettings')?->taxSettings($site);
            if ($answer !== null && !self::validSettings($answer)) {
                throw new \UnexpectedValueException('invalid answer');
            }
        } catch (\Throwable $e) {
            $di['logger']->warning(sprintf('Could not read the tax settings for client #%d: %s', $clientId, $e->getMessage()));

            throw new \Clientlix\InformationException('Tax cannot be calculated on this site right now.');
        }

        return $answer;
    }

    /** The first of `$rules` for a place, in the installation's order: its state's, else its whole country's, else every country's. */
    public static function ruleFor(array $rules, ?string $country, ?string $state): ?array
    {
        $norm = static fn (mixed $value): string => mb_strtolower(trim((string) $value));
        [$country, $state] = [$norm($country), $norm($state)];
        foreach (array_unique([[$country, $state], [$country, ''], ['', '']], SORT_REGULAR) as [$ruleCountry, $ruleState]) {
            // A state's rule needs its country.
            if ($ruleCountry === '' && $ruleState !== '') {
                continue;
            }
            foreach ($rules as $rule) {
                if ($norm($rule['country'] ?? null) === $ruleCountry && $norm($rule['state'] ?? null) === $ruleState) {
                    return $rule;
                }
            }
        }

        return null;
    }

    private static function validSettings(mixed $answer): bool
    {
        if (!is_array($answer) || !is_bool($answer['enabled'] ?? null) || !is_bool($answer['inclusive'] ?? null) || !is_array($answer['rules'] ?? null) || !array_is_list($answer['rules'])) {
            return false;
        }
        foreach ($answer['rules'] as $rule) {
            if (!is_array($rule) || !is_string($rule['name'] ?? null) || trim($rule['name']) === '' || !is_numeric($rule['rate'] ?? null)
                || (float) $rule['rate'] < 0 || (float) $rule['rate'] > 100 || !is_string($rule['country'] ?? '') || !is_string($rule['state'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Clientlix core patch (forum #172): an invoice's tax name as its reader sees it, as WHMCS dynamic translations:
     * the own name in $locale (the page language when null, Product/Translations.php kind `tax`) of the rule with the
     * saved name and rate for the buyer's place (its country and state, its country, or every country, as
     * getLocationTaxRate() picks); else the name saved on the invoice. The invoice keeps the rule's saved name (the accounting sync and reports key on it).
     */
    public function displayName(\Model_Invoice $invoice, ?string $locale = null): string
    {
        return $this->ruleName((string) $invoice->taxname, (float) $invoice->taxrate, $invoice->buyer_country, $invoice->buyer_state, $locale);
    }

    /** displayName() for any taxed document (a quote, the checkout): its saved tax name and rate, the buyer's place. */
    public function ruleName(string $name, float $rate, ?string $country, ?string $state, ?string $locale = null): string
    {
        // Rates to the cent (a quote stores two decimals) and places as the database compares them (case-insensitive).
        $rules = $name === '' ? [] : array_filter($this->di['db']->find('Tax'), static fn (\Model_Tax $tax): bool => trim((string) $tax->name) === trim($name) && abs(round((float) $tax->taxrate, 2) - round($rate, 2)) < 0.00001);
        $same = static fn (mixed $a, ?string $b): bool => strcasecmp(trim((string) $a), trim((string) $b)) === 0;
        $fit = static fn (\Model_Tax $tax): int => match (true) {
            $tax->country && $same($tax->country, $country) && $tax->state && $same($tax->state, $state) => 3,
            $tax->country && $same($tax->country, $country) && !$tax->state => 2,
            !$tax->country => 1,
            default => 0,
        };
        // Another country's rule never names this invoice (its own rule was deleted): the saved name then.
        $rules = array_values(array_filter($rules, static fn (\Model_Tax $tax): bool => $fit($tax) > 0));
        usort($rules, static fn (\Model_Tax $a, \Model_Tax $b): int => $fit($b) <=> $fit($a));

        return $rules ? \Clientlix\Mod\Product\Translations::text($this->di, 'tax', (int) $rules[0]->id, 'title', $name, $locale) ?? $name : $name;
    }

    public function getTax(\Model_Invoice $invoice)
    {
        if ($invoice->taxrate <= 0) {
            return 0;
        }

        $tax = 0;
        $invoiceItems = $this->di['db']->find('InvoiceItem', 'invoice_id = ?', [$invoice->id]);
        $invoiceItemService = $this->di['mod_service']('Invoice', 'InvoiceItem');
        foreach ($invoiceItems as $item) {
            $tax += $invoiceItemService->getTax($item) * $item->quantity;
        }

        return $tax;
    }

    public function delete(\Model_Tax $model): bool
    {
        $name = $model->name;
        $this->di['db']->trash($model);
        $this->di['logger']->info('Deleted tax rule %s', $name);

        return true;
    }

    /** Clientlix: a tax rate from 0 to 100, a decimal comma read as a point ("14,5" was shown as 14,5% and charged 14%). */
    public static function validRate(mixed $rate): string
    {
        $rate = str_replace(',', '.', trim((string) $rate));
        if (!is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100) {
            throw new \Clientlix\InformationException('The tax rate must be a number from 0 to 100.');
        }

        return rtrim(rtrim(number_format((float) $rate, 4, '.', ''), '0'), '.');
    }

    public function create(array $data)
    {
        $model = $this->di['db']->dispense('Tax');
        $model->name = $data['name'];
        $model->country = (!isset($data['country']) || empty($data['country'])) ? null : $data['country'];
        $model->state = (!isset($data['state']) || empty($data['state'])) ? null : $data['state'];
        $model->taxrate = self::validRate($data['taxrate'] ?? null);
        $model->created_at = date('Y-m-d H:i:s');
        $model->updated_at = date('Y-m-d H:i:s');
        $newId = $this->di['db']->store($model);

        $this->di['logger']->info('Created new tax rule %s', $model->name);

        return $newId;
    }

    public function update(\Model_Tax $model, array $data): bool
    {
        $model->name = $data['name'];
        $model->country = (!isset($data['country']) || empty($data['country'])) ? null : $data['country'];
        $model->state = (!isset($data['state']) || empty($data['state'])) ? null : $data['state'];
        $model->taxrate = self::validRate($data['taxrate'] ?? null);
        $model->updated_at = date('Y-m-d H:i:s');
        $this->di['db']->store($model);

        $this->di['logger']->info('Updated tax rule %s', $model->name);

        return true;
    }

    public function getSearchQuery($data): array
    {
        $sql = 'SELECT *
            FROM tax
            ORDER BY id desc';

        return [$sql, []];
    }

    public function toApiArray(\Model_Tax $model, $deep = false, $identity = null)
    {
        return $this->di['db']->toArray($model);
    }
}
