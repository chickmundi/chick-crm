<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class PaymentRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_finance_payments';
    }

    protected function columns(): array
    {
        return ['document_id', 'amount_minor', 'currency', 'paid_on', 'method', 'reference', 'note', 'created_by', 'created_at', 'voided_at', 'voided_by'];
    }

    protected function uuidColumns(): array
    {
        return ['document_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'voided_by', 'amount_minor'];
    }

    /** @return list<array<string, mixed>> Oldest first, voided ones included. */
    public function forDocument(string $documentId): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE document_id = %s ORDER BY paid_on ASC, created_at ASC",
            Uuid::toBytes($documentId)
        ), ARRAY_A));
    }

    public function activeTotal(string $documentId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COALESCE(SUM(amount_minor), 0) FROM {$this->table()} WHERE document_id = %s AND voided_at IS NULL",
            Uuid::toBytes($documentId)
        ));
    }
}
