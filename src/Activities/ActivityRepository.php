<?php

declare(strict_types=1);

namespace ChickCRM\Activities;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class ActivityRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_activities';
    }

    protected function columns(): array
    {
        return [
            'subject_type', 'subject_id', 'kind', 'summary', 'body', 'occurred_at', 'source',
            'external_id', 'verified_by_integration', 'created_by', 'created_at',
        ];
    }

    protected function uuidColumns(): array
    {
        return ['subject_id'];
    }

    protected function boolColumns(): array
    {
        return ['verified_by_integration'];
    }

    /**
     * Newest first. $subjects is a list of [type, id] pairs, e.g. a client and its deals.
     *
     * @param list<array{0: string, 1: string}> $subjects
     * @return list<array<string, mixed>>
     */
    public function forSubjects(array $subjects, int $limit, ?string $before): array
    {
        global $wpdb;
        if ($subjects === []) {
            return [];
        }
        $clauses = [];
        $args = [];
        foreach ($subjects as [$type, $id]) {
            $clauses[] = '(subject_type = %s AND subject_id = %s)';
            $args[] = $type;
            $args[] = Uuid::toBytes($id);
        }
        $where = '(' . implode(' OR ', $clauses) . ')';
        if ($before !== null) {
            $where .= ' AND occurred_at < %s';
            $args[] = $before;
        }
        $args[] = $limit;
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$this->table()} WHERE {$where} ORDER BY occurred_at DESC, id DESC LIMIT %d",
                ...$args
            ),
            ARRAY_A
        );

        return $this->hydrateAll($rows);
    }
}
