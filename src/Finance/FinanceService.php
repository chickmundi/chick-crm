<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\Input;
use ChickCRM\Core\Money;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Projects\ProjectRepository;
use InvalidArgumentException;

/**
 * Quotes and invoices.
 *
 * Quote: draft → sent (gets its number) → accepted or declined; a sent quote past its date shows as
 * expired. An accepted quote can become a draft invoice.
 * Invoice: draft → issued (gets its number) → paid once payments cover the total. An issued invoice
 * never changes: mistakes are fixed by voiding it (with a reason) and issuing a new one.
 *
 * Sending or issuing needs an explicit confirm flag, so nothing goes out by accident. The CRM does
 * not email anything: the person sends the printed PDF themselves.
 */
final class FinanceService
{
    public const KINDS = ['quote', 'invoice'];
    public const PAYMENT_METHODS = ['etransfer', 'bank_transfer', 'card', 'cash', 'cheque', 'mobile_money', 'paypal', 'stripe', 'other'];

    public function __construct(
        private readonly DocumentRepository $documents = new DocumentRepository(),
        private readonly PaymentRepository $payments = new PaymentRepository(),
        private readonly ClientRepository $clients = new ClientRepository(),
        private readonly ProjectRepository $projects = new ProjectRepository()
    ) {
    }

    /**
     * @param array<string, mixed> $filters kind, client_id, status
     * @return array{documents: list<array<string, mixed>>, outstanding: list<array<string, mixed>>}
     */
    public function list(array $filters): array
    {
        $clean = [];
        if (isset($filters['kind']) && in_array($filters['kind'], self::KINDS, true)) {
            $clean['kind'] = $filters['kind'];
        }
        if (isset($filters['client_id']) && is_string($filters['client_id']) && Uuid::isValid($filters['client_id'])) {
            $clean['client_id'] = strtolower($filters['client_id']);
        }
        if (isset($filters['status']) && is_string($filters['status']) && preg_match('/^[a-z]{1,12}$/', $filters['status']) === 1) {
            $clean['status'] = $filters['status'];
        }
        $docs = array_map([self::class, 'decorate'], $this->documents->listing($clean));

        // Money still owed on issued invoices, per currency (never converted).
        $owed = [];
        foreach ($this->documents->listing(['kind' => 'invoice', 'status' => 'issued'] + array_intersect_key($clean, ['client_id' => 1]), 1000) as $doc) {
            $doc = self::decorate($doc);
            $c = (string) $doc['currency'];
            $owed[$c] ??= ['currency' => $c, 'balance_minor' => 0, 'overdue_minor' => 0, 'invoices' => 0, 'overdue_invoices' => 0];
            $owed[$c]['balance_minor'] += $doc['balance_minor'];
            $owed[$c]['invoices']++;
            if ($doc['overdue']) {
                $owed[$c]['overdue_minor'] += $doc['balance_minor'];
                $owed[$c]['overdue_invoices']++;
            }
        }
        $outstanding = [];
        foreach ($owed as $c => $row) {
            $outstanding[] = $row + ['balance' => Money::ofMinor($row['balance_minor'], $c)->toDecimalString(), 'overdue' => Money::ofMinor($row['overdue_minor'], $c)->toDecimalString()];
        }

        return ['documents' => $docs, 'outstanding' => $outstanding];
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $doc = $this->active($id);
        $client = $this->clients->find((string) $doc['client_id']);
        $doc = self::decorate($doc);
        $doc['client_name'] = $client['display_name'] ?? null;
        $doc['payments'] = array_map(static fn (array $p): array => $p + ['amount' => Money::ofMinor((int) $p['amount_minor'], (string) $p['currency'])->toDecimalString()],
            $doc['kind'] === 'invoice' ? $this->payments->forDocument($id) : []);
        $doc['quote_number'] = null;
        if ($doc['quote_id'] !== null) {
            $quote = $this->documents->find((string) $doc['quote_id']);
            $doc['quote_number'] = $quote['number'] ?? null;
        }
        $doc['invoice_id'] = null;
        if ($doc['kind'] === 'quote') {
            $invoice = $this->documents->invoiceForQuote($id);
            $doc['invoice_id'] = $invoice['id'] ?? null;
        }
        $doc['print_url'] = PrintPage::url($id);

        return $doc;
    }

    /**
     * A new draft for a client.
     *
     * @param array<string, mixed> $input kind, currency?, tax_code?, language?, title?, project_id?, lines?, notes?, terms?, due_date?
     * @return array<string, mixed>
     */
    public function create(string $clientId, array $input): array
    {
        $client = $this->activeClient($clientId);
        $kind = $input['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
            throw new ValidationException(['kind' => 'Choose quote or invoice.']);
        }
        $settings = FinanceSettings::get();
        $currency = isset(Money::DECIMALS[(string) $client['default_currency']]) ? (string) $client['default_currency'] : 'CAD';
        $draft = [
            'kind' => $kind,
            'client_id' => $clientId,
            'status' => 'draft',
            'language' => str_starts_with((string) $client['preferred_language'], 'fr') ? 'fr' : 'en',
            'currency' => $currency,
            'tax_code' => $currency === 'XAF' ? 'none' : (string) $settings['default_tax_code'],
            'lines' => [],
            'terms' => (string) $settings['terms'] !== '' ? (string) $settings['terms'] : null,
        ];
        $data = $this->validate($input + ['lines' => []], $draft, $clientId);
        $row = array_merge($draft, $data);
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->documents->insert($id, self::toRow($row) + ['created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now]);
        AuditLog::record('create', 'ccrm_finance_documents', $id, null, ['kind' => $kind, 'client_id' => $clientId, 'currency' => $row['currency']]);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $doc = $this->draft($id);
        $data = $this->validate($input, $doc, (string) $doc['client_id']);
        $row = array_merge($doc, $data);
        $this->documents->update($id, self::toRow($row) + ['updated_at' => current_time('mysql', true)]);
        AuditLog::record('update', 'ccrm_finance_documents', $id, self::auditView($doc), self::auditView($row));

        return $this->get($id);
    }

    /**
     * Sends a quote or issues an invoice: it gets its number, the seller and client details are
     * copied onto it, and it can no longer be edited.
     *
     * @param array<string, mixed> $input confirm: true
     * @return array<string, mixed>
     */
    public function issue(string $id, array $input): array
    {
        self::requireConfirm($input);
        $doc = $this->draft($id);
        $client = $this->activeClient((string) $doc['client_id']);
        $settings = FinanceSettings::get();
        $errors = [];
        if ($doc['lines'] === []) {
            $errors['lines'] = 'Add at least one line first.';
        }
        if ($doc['kind'] === 'invoice' && (int) $doc['total_minor'] <= 0) {
            $errors['lines'] = 'An invoice total must be above zero.';
        }
        if ((int) $doc['total_minor'] < 0) {
            $errors['lines'] = 'The total cannot be below zero.';
        }
        if (trim((string) $settings['business_name']) === '') {
            $errors['settings'] = 'Add your business name in Settings (Quotes and invoices) first.';
        }
        $keys = array_column(Taxes::components((string) $doc['tax_code']), 'key');
        if (array_intersect($keys, ['gst', 'hst']) !== [] && trim((string) $settings['gst_number']) === '') {
            $errors['settings'] = 'Add your GST/HST number in Settings before charging GST or HST.';
        }
        if (in_array('qst', $keys, true) && trim((string) $settings['qst_number']) === '') {
            $errors['settings'] = 'Add your QST number in Settings before charging QST.';
        }
        $today = wp_date('Y-m-d');
        $due = $doc['due_date'];
        if ($due === null) {
            $days = (int) ($doc['kind'] === 'quote' ? $settings['quote_valid_days'] : $settings['payment_terms_days']);
            $due = gmdate('Y-m-d', (int) strtotime($today . ' +' . $days . ' days'));
        } elseif ($due < $today) {
            $errors['due_date'] = $doc['kind'] === 'quote' ? 'The "valid until" date is in the past.' : 'The due date is in the past.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $prefix = (string) ($doc['kind'] === 'quote' ? $settings['quote_prefix'] : $settings['invoice_prefix']);
        $number = Numbering::next($prefix, (int) substr((string) $today, 0, 4));
        $status = $doc['kind'] === 'quote' ? 'sent' : 'issued';
        $now = current_time('mysql', true);
        $seller = array_intersect_key($settings, array_flip(['business_name', 'address', 'email', 'phone', 'website', 'gst_number', 'qst_number', 'payment_instructions']));
        $buyer = array_intersect_key($client, array_flip(['display_name', 'legal_name', 'email', 'phone', 'address_line', 'city', 'region', 'country']));
        $this->documents->update($id, [
            'number' => $number,
            'status' => $status,
            'issue_date' => $today,
            'due_date' => $due,
            'seller' => (string) wp_json_encode($seller),
            'buyer' => (string) wp_json_encode($buyer),
            'issued_at' => $now,
            'issued_by' => get_current_user_id() ?: null,
            'updated_at' => $now,
        ]);
        AuditLog::record($doc['kind'] === 'quote' ? 'send' : 'issue', 'ccrm_finance_documents', $id, ['status' => 'draft'], ['status' => $status, 'number' => $number, 'total_minor' => $doc['total_minor'], 'currency' => $doc['currency']]);
        ActivityService::system('client', (string) $doc['client_id'], $doc['kind'] === 'quote' ? 'quote_sent' : 'invoice_issued', sprintf(
            '%s %s %s: %s %s',
            $doc['kind'] === 'quote' ? 'Quote' : 'Invoice',
            $number,
            $doc['kind'] === 'quote' ? 'marked as sent' : 'issued',
            Money::ofMinor((int) $doc['total_minor'], (string) $doc['currency'])->toDecimalString(),
            $doc['currency']
        ));

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function decide(string $id, string $decision): array
    {
        if (!in_array($decision, ['accepted', 'declined'], true)) {
            throw new ValidationException(['decision' => 'Choose accepted or declined.']);
        }
        $doc = $this->active($id);
        if ($doc['kind'] !== 'quote' || $doc['status'] !== 'sent') {
            throw new ValidationException(['status' => 'Only a sent quote can be accepted or declined.']);
        }
        $now = current_time('mysql', true);
        $this->documents->update($id, ['status' => $decision, 'decided_at' => $now, 'updated_at' => $now]);
        AuditLog::record($decision === 'accepted' ? 'accept' : 'decline', 'ccrm_finance_documents', $id, ['status' => 'sent'], ['status' => $decision]);
        ActivityService::system('client', (string) $doc['client_id'], 'quote_' . $decision, sprintf('Quote %s %s by the client', (string) $doc['number'], $decision));

        return $this->get($id);
    }

    /**
     * A draft invoice with the accepted quote's lines. One live invoice per quote.
     *
     * @return array<string, mixed>
     */
    public function invoiceFromQuote(string $quoteId): array
    {
        $quote = $this->active($quoteId);
        if ($quote['kind'] !== 'quote' || $quote['status'] !== 'accepted') {
            throw new ValidationException(['status' => 'Only an accepted quote can become an invoice.']);
        }
        if ($this->documents->invoiceForQuote($quoteId) !== null) {
            throw new ValidationException(['status' => 'This quote already has an invoice.']);
        }
        $this->activeClient((string) $quote['client_id']);

        return $this->copyAsDraft($quote, 'invoice', $quoteId);
    }

    /**
     * A new draft with the same content (same kind).
     *
     * @return array<string, mixed>
     */
    public function duplicate(string $id): array
    {
        $doc = $this->active($id);
        $this->activeClient((string) $doc['client_id']);

        return $this->copyAsDraft($doc, (string) $doc['kind'], $doc['quote_id']);
    }

    /** Throws away a draft. Drafts have no number, so nothing is lost from the sequence. */
    public function discard(string $id): void
    {
        $doc = $this->draft($id);
        $now = current_time('mysql', true);
        $this->documents->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        AuditLog::record('discard', 'ccrm_finance_documents', $id, ['status' => 'draft'], ['archived_at' => $now]);
    }

    /**
     * Cancels a sent quote or an issued invoice. Its number stays used and it stays on record.
     *
     * @param array<string, mixed> $input reason, confirm: true
     * @return array<string, mixed>
     */
    public function void(string $id, array $input): array
    {
        self::requireConfirm($input);
        $doc = $this->active($id);
        if ($doc['status'] === 'draft' || $doc['status'] === 'void') {
            throw new ValidationException(['status' => $doc['status'] === 'draft' ? 'Discard a draft instead.' : 'Already void.']);
        }
        if ($doc['kind'] === 'invoice' && $this->payments->activeTotal($id) > 0) {
            throw new ValidationException(['status' => 'Cancel its payments first: a paid invoice cannot be voided.']);
        }
        $reason = Input::text($input['reason'] ?? null);
        if ($reason === null || mb_strlen($reason) > 500) {
            throw new ValidationException(['reason' => 'Say why (up to 500 characters).']);
        }
        $now = current_time('mysql', true);
        $this->documents->update($id, ['status' => 'void', 'voided_at' => $now, 'voided_by' => get_current_user_id() ?: null, 'void_reason' => $reason, 'updated_at' => $now]);
        AuditLog::record('void', 'ccrm_finance_documents', $id, ['status' => $doc['status']], ['status' => 'void', 'reason' => $reason]);
        ActivityService::system('client', (string) $doc['client_id'], $doc['kind'] . '_voided', sprintf('%s %s voided: %s', $doc['kind'] === 'quote' ? 'Quote' : 'Invoice', (string) $doc['number'], $reason));

        return $this->get($id);
    }

    /**
     * Records money received against an issued invoice. Never more than what is still owed.
     *
     * @param array<string, mixed> $input amount, paid_on, method, reference?, note?
     * @return array<string, mixed>
     */
    public function addPayment(string $invoiceId, array $input): array
    {
        $doc = $this->active($invoiceId);
        if ($doc['kind'] !== 'invoice' || $doc['status'] !== 'issued') {
            throw new ValidationException(['status' => 'Payments can only be recorded on an issued invoice that is not fully paid.']);
        }
        $currency = (string) $doc['currency'];
        $data = [];
        $errors = [];
        try {
            $amount = Money::parse(str_replace([' ', ','], ['', '.'], is_scalar($input['amount'] ?? null) ? (string) $input['amount'] : ''), $currency);
        } catch (InvalidArgumentException $e) {
            $amount = null;
            $errors['amount'] = $e->getMessage();
        }
        $balance = (int) $doc['total_minor'] - $this->payments->activeTotal($invoiceId);
        if ($amount !== null && ($amount->minor <= 0 || $amount->minor > $balance)) {
            $errors['amount'] = sprintf('Enter an amount above 0 and at most the balance of %s %s.', Money::ofMinor($balance, $currency)->toDecimalString(), $currency);
        }
        Input::date($input + ['paid_on' => null], 'paid_on', $data, $errors);
        if (!isset($errors['paid_on']) && ($data['paid_on'] ?? null) === null) {
            $errors['paid_on'] = 'Enter the date the money was received.';
        } elseif (isset($data['paid_on']) && $data['paid_on'] > wp_date('Y-m-d')) {
            $errors['paid_on'] = 'The date cannot be in the future.';
        }
        Input::choice($input + ['method' => null], 'method', self::PAYMENT_METHODS, $data, $errors);
        Input::string($input, 'reference', 200, $data, $errors);
        Input::string($input, 'note', 500, $data, $errors);
        if ($errors !== [] || $amount === null) {
            throw new ValidationException($errors);
        }
        $paymentId = Uuid::v7();
        $this->payments->insert($paymentId, [
            'document_id' => $invoiceId,
            'amount_minor' => $amount->minor,
            'currency' => $currency,
            'paid_on' => $data['paid_on'],
            'method' => $data['method'],
            'reference' => $data['reference'] ?? null,
            'note' => $data['note'] ?? null,
            'created_by' => get_current_user_id() ?: null,
            'created_at' => current_time('mysql', true),
        ]);
        AuditLog::record('create', 'ccrm_finance_payments', $paymentId, null, ['document_id' => $invoiceId, 'amount_minor' => $amount->minor, 'currency' => $currency, 'method' => $data['method']]);
        $this->syncPaid($doc);
        ActivityService::system('client', (string) $doc['client_id'], 'payment_received', sprintf('Payment of %s %s recorded on invoice %s', $amount->toDecimalString(), $currency, (string) $doc['number']));

        return $this->get($invoiceId);
    }

    /**
     * Cancels a payment recorded by mistake; it stays on record, crossed out.
     *
     * @return array<string, mixed>
     */
    public function voidPayment(string $paymentId): array
    {
        $payment = $this->payments->find($paymentId);
        if ($payment === null || $payment['voided_at'] !== null) {
            throw new NotFoundException();
        }
        $doc = $this->active((string) $payment['document_id']);
        if ($doc['status'] === 'void') {
            throw new NotFoundException();
        }
        $this->payments->update($paymentId, ['voided_at' => current_time('mysql', true), 'voided_by' => get_current_user_id() ?: null]);
        AuditLog::record('void', 'ccrm_finance_payments', $paymentId, ['voided_at' => null], ['document_id' => $doc['id'], 'amount_minor' => $payment['amount_minor']]);
        $this->syncPaid($doc);

        return $this->get((string) $doc['id']);
    }

    /**
     * Adds balance, overdue and expiry flags and decimal amounts.
     *
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    public static function decorate(array $doc, ?string $today = null): array
    {
        $today ??= wp_date('Y-m-d');
        $currency = (string) $doc['currency'];
        $total = (int) $doc['total_minor'];
        $paid = (int) $doc['paid_minor'];
        $balance = $doc['kind'] === 'invoice' && in_array($doc['status'], ['issued', 'paid'], true) ? $total - $paid : 0;
        $due = $doc['due_date'] ?? null;
        $overdue = $doc['kind'] === 'invoice' && $doc['status'] === 'issued' && $balance > 0 && $due !== null && $due < $today;
        $doc['balance_minor'] = $balance;
        $doc['overdue'] = $overdue;
        $doc['days_overdue'] = $overdue ? (int) ((strtotime((string) $today) - strtotime((string) $due)) / 86400) : 0;
        $doc['expired'] = $doc['kind'] === 'quote' && $doc['status'] === 'sent' && $due !== null && $due < $today;
        foreach (['subtotal', 'tax', 'total', 'paid', 'balance'] as $field) {
            $doc[$field] = Money::ofMinor((int) $doc[$field . '_minor'], $currency)->toDecimalString();
        }

        return $doc;
    }

    /**
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private function copyAsDraft(array $doc, string $kind, ?string $quoteId): array
    {
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $row = [
            'kind' => $kind,
            'client_id' => $doc['client_id'],
            'project_id' => $doc['project_id'],
            'quote_id' => $quoteId,
            'status' => 'draft',
            'language' => $doc['language'],
            'currency' => $doc['currency'],
            'tax_code' => $doc['tax_code'],
            'title' => $doc['title'],
            'lines' => $doc['lines'],
            'notes' => $doc['notes'],
            'terms' => $doc['terms'],
            'due_date' => null,
        ];
        $this->documents->insert($id, self::toRow($row) + ['created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now]);
        AuditLog::record('create', 'ccrm_finance_documents', $id, null, ['kind' => $kind, 'copied_from' => $doc['id']]);

        return $this->get($id);
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private function validate(array $input, array $current, string $clientId): array
    {
        $data = [];
        $errors = [];
        Input::choice($input, 'currency', array_keys(Money::DECIMALS), $data, $errors);
        Input::choice($input, 'tax_code', Taxes::codes(), $data, $errors);
        Input::choice($input, 'language', ['fr', 'en'], $data, $errors);
        Input::string($input, 'title', 200, $data, $errors);
        Input::longText($input, 'notes', 2000, $data, $errors);
        Input::longText($input, 'terms', 2000, $data, $errors);
        Input::date($input, 'due_date', $data, $errors);
        Input::uuid($input, 'project_id', $data, $errors, true);
        if (!empty($data['project_id'])) {
            $project = $this->projects->find((string) $data['project_id']);
            if ($project === null || $project['client_id'] !== $clientId) {
                $errors['project_id'] = 'Project not found for this client.';
            }
        }
        $currency = (string) ($data['currency'] ?? $current['currency']);
        $taxCode = (string) ($data['tax_code'] ?? $current['tax_code']);
        if ($currency === 'XAF' && $taxCode !== 'none') {
            $errors['tax_code'] = 'Canadian sales taxes do not apply to XAF documents.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        // Lines are re-priced when the currency changes, so decimals always match it.
        $lines = array_key_exists('lines', $input) ? $input['lines'] : (isset($data['currency']) ? $current['lines'] : null);
        if ($lines !== null) {
            $data['lines'] = Calculator::lines($lines, $currency);
        }
        $totals = Calculator::totals($data['lines'] ?? $current['lines'], $taxCode, $currency);
        $data['taxes'] = $totals['taxes'];
        $data['subtotal_minor'] = $totals['subtotal_minor'];
        $data['tax_minor'] = $totals['tax_minor'];
        $data['total_minor'] = $totals['total_minor'];

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, string|int|null>
     */
    private static function toRow(array $row): array
    {
        $out = [];
        foreach (['kind', 'client_id', 'project_id', 'quote_id', 'status', 'language', 'currency', 'tax_code', 'title', 'due_date', 'notes', 'terms'] as $k) {
            if (array_key_exists($k, $row)) {
                $out[$k] = $row[$k] === null ? null : (string) $row[$k];
            }
        }
        $lines = $row['lines'] ?? [];
        $out['line_items'] = (string) wp_json_encode($lines);
        $totals = isset($row['total_minor'], $row['taxes']) ? $row : Calculator::totals($lines, (string) $row['tax_code'], (string) $row['currency']);
        $out['taxes'] = (string) wp_json_encode($totals['taxes']);
        foreach (['subtotal_minor', 'tax_minor', 'total_minor'] as $k) {
            $out[$k] = (int) $totals[$k];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $doc
     * @return array<string, mixed>
     */
    private static function auditView(array $doc): array
    {
        return array_intersect_key($doc, array_flip(['currency', 'tax_code', 'language', 'title', 'due_date', 'notes', 'terms', 'lines', 'total_minor']));
    }

    /** @param array<string, mixed> $doc */
    private function syncPaid(array $doc): void
    {
        $id = (string) $doc['id'];
        $paid = $this->payments->activeTotal($id);
        $status = $paid >= (int) $doc['total_minor'] ? 'paid' : 'issued';
        $this->documents->update($id, ['paid_minor' => $paid, 'status' => $status, 'updated_at' => current_time('mysql', true)]);
        if ($status !== $doc['status']) {
            AuditLog::record('status', 'ccrm_finance_documents', $id, ['status' => $doc['status']], ['status' => $status]);
        }
    }

    /** @param array<string, mixed> $input */
    private static function requireConfirm(array $input): void
    {
        if (($input['confirm'] ?? null) !== true) {
            throw new ValidationException(['confirm' => 'Confirm this step: it cannot be undone.']);
        }
    }

    /** @return array<string, mixed> */
    private function activeClient(string $clientId): array
    {
        $client = $this->clients->find($clientId);
        if ($client === null || $client['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $client;
    }

    /** @return array<string, mixed> */
    private function active(string $id): array
    {
        $doc = $this->documents->find($id);
        if ($doc === null || $doc['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $doc;
    }

    /** @return array<string, mixed> */
    private function draft(string $id): array
    {
        $doc = $this->active($id);
        if ($doc['status'] !== 'draft') {
            throw new ValidationException(['status' => 'Only a draft can be changed. Duplicate it to make a new draft.']);
        }

        return $doc;
    }
}
