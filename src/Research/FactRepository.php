<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class FactRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_facts';
    }

    protected function columns(): array
    {
        return ['subject_type', 'subject_id', 'run_id', 'field_key', 'value', 'source_id', 'source_type', 'source_url',
            'evidence_quote', 'confidence', 'status', 'accepted_by', 'accepted_at', 'superseded_by', 'created_by', 'created_at', 'updated_at'];
    }

    protected function uuidColumns(): array
    {
        return ['subject_id', 'run_id', 'source_id', 'superseded_by'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'accepted_by'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        $field = FactFields::get((string) $row['field_key']);
        $row['label'] = $field['label'] ?? $row['field_key'];
        $row['group'] = $field['group'] ?? 'other';

        return $row;
    }

    /**
     * Current facts for a subject (superseded ones are left out).
     *
     * @param list<string>|null $statuses
     * @return list<array<string, mixed>>
     */
    public function forSubject(string $type, string $id, ?array $statuses = null, ?string $runId = null): array
    {
        global $wpdb;
        $where = 'subject_type = %s AND subject_id = %s AND superseded_by IS NULL';
        $args = [$type, Uuid::toBytes($id)];
        if ($statuses !== null && $statuses !== []) {
            $where .= ' AND status IN (' . implode(',', array_fill(0, count($statuses), '%s')) . ')';
            array_push($args, ...$statuses);
        }
        if ($runId !== null) {
            $where .= ' AND run_id = %s';
            $args[] = Uuid::toBytes($runId);
        }

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE {$where} ORDER BY field_key ASC, FIELD(confidence,'high','medium','low'), created_at ASC LIMIT 1000",
            ...$args
        ), ARRAY_A));
    }

    /** @return list<array<string, mixed>> Verified facts for one field of a subject. */
    public function verified(string $type, string $id, string $field): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE subject_type = %s AND subject_id = %s AND field_key = %s AND status = 'verified' AND superseded_by IS NULL",
            $type, Uuid::toBytes($id), $field
        ), ARRAY_A));
    }

    /** Whether the same value is already recorded for this subject and field (so re-imports don't pile up duplicates). */
    public function duplicate(string $type, string $id, string $field, string $value): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table()} WHERE subject_type = %s AND subject_id = %s AND field_key = %s AND value = %s AND superseded_by IS NULL AND status <> 'rejected'",
            $type, Uuid::toBytes($id), $field, $value
        )) > 0;
    }
}
