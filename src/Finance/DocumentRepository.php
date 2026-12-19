<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class DocumentRepository extends Repository
{
    private const JSON = ['line_items', 'taxes', 'seller', 'buyer'];

    protected function tableName(): string
    {
        return 'ccrm_finance_documents';
    }

    protected function columns(): array
    {
        return ['kind', 'number', 'client_id', 'project_id', 'quote_id', 'status', 'language', 'currency', 'tax_code', 'title', 'issue_date', 'due_date',
            'line_items', 'taxes', 'subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor', 'notes', 'terms', 'seller', 'buyer',
            'issued_at', 'issued_by', 'decided_at', 'voided_at', 'voided_by', 'void_reason', 'created_by', 'created_at', 'updated_at', 'archived_at'];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'project_id', 'quote_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'issued_by', 'voided_by', 'subtotal_minor', 'tax_minor', 'total_minor', 'paid_minor'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        foreach (self::JSON as $column) {
            if (array_key_exists($column, $row)) {
                $decoded = is_string($row[$column]) ? json_decode($row[$column], true) : null;
                $row[$column] = is_array($decoded) ? $decoded : ($column === 'line_items' || $column === 'taxes' ? [] : null);
            }
        }
        // The API calls them "lines"; the column cannot, as LINES is reserved in MySQL.
        if (array_key_exists('line_items', $row)) {
            $row['lines'] = $row['line_items'];
            unset($row['line_items']);
        }

        return $row;
    }

    /**
     * Without lines, newest first.
     *
     * @param array{kind?: string|null, client_id?: string|null, status?: string|null} $filters
     * @return list<array<string, mixed>>
     */
    public function listing(array $filters, int $limit = 300): array
    {
        global $wpdb;
        $clients = $wpdb->prefix . 'ccrm_clients';
        $where = ['d.archived_at IS NULL'];
        $args = [];
        if (!empty($filters['kind'])) {
            $where[] = 'd.kind = %s';
            $args[] = $filters['kind'];
        }
        if (!empty($filters['client_id'])) {
            $where[] = 'd.client_id = %s';
            $args[] = Uuid::toBytes($filters['client_id']);
        }
        if (!empty($filters['status'])) {
            $where[] = 'd.status = %s';
            $args[] = $filters['status'];
        }
        $args[] = $limit;
        $sql = "SELECT d.id, d.kind, d.number, d.client_id, d.project_id, d.quote_id, d.status, d.language, d.currency, d.title, d.issue_date, d.due_date,
                d.subtotal_minor, d.tax_minor, d.total_minor, d.paid_minor, d.issued_at, d.decided_at, d.voided_at, d.created_at, d.updated_at,
                c.display_name AS client_name
            FROM {$this->table()} d LEFT JOIN {$clients} c ON c.id = d.client_id
            WHERE " . implode(' AND ', $where) . ' ORDER BY d.created_at DESC LIMIT %d';

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A));
    }

    /** @return array<string, mixed>|null The live (not archived, not void) invoice made from a quote. */
    public function invoiceForQuote(string $quoteId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE quote_id = %s AND kind = 'invoice' AND archived_at IS NULL AND status <> 'void' LIMIT 1",
            Uuid::toBytes($quoteId)
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }
}
