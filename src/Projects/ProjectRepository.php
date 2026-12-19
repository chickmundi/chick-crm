<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

use ChickCRM\Core\Money;
use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class ProjectRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_projects';
    }

    protected function columns(): array
    {
        return [
            'client_id', 'deal_id', 'type_id', 'name', 'status', 'stage_key', 'stages', 'priority', 'manager_id',
            'start_date', 'due_date', 'budget_minor', 'currency', 'progress_pct', 'next_action', 'description',
            'completed_at', 'created_by', 'created_at', 'updated_at', 'archived_at',
        ];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'deal_id', 'type_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'manager_id', 'budget_minor', 'progress_pct', 'tasks_total', 'tasks_done', 'tasks_overdue'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        $stages = is_string($row['stages'] ?? null) ? json_decode($row['stages'], true) : null;
        $row['stages'] = is_array($stages) ? $stages : [];
        $row['budget'] = $row['budget_minor'] !== null
            ? Money::ofMinor((int) $row['budget_minor'], (string) $row['currency'])->toArray()
            : null;

        return $row;
    }

    /**
     * Active projects with client name and task counts.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $clientId, ?string $status, string $query, ?int $managerId, int $limit): array
    {
        global $wpdb;
        $tasks = $wpdb->prefix . 'ccrm_tasks';
        $clients = $wpdb->prefix . 'ccrm_clients';
        $where = ['p.archived_at IS NULL'];
        $args = [gmdate('Y-m-d')];
        if ($clientId !== null) {
            $where[] = 'p.client_id = %s';
            $args[] = Uuid::toBytes($clientId);
        }
        if ($status !== null) {
            $where[] = 'p.status = %s';
            $args[] = $status;
        }
        if ($managerId !== null) {
            $where[] = 'p.manager_id = %d';
            $args[] = $managerId;
        }
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(p.name LIKE %s OR c.display_name LIKE %s)';
            array_push($args, $like, $like);
        }
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.*, c.display_name AS client_name,
                (SELECT COUNT(*) FROM {$tasks} t WHERE t.project_id = p.id AND t.archived_at IS NULL) AS tasks_total,
                (SELECT COUNT(*) FROM {$tasks} t WHERE t.project_id = p.id AND t.archived_at IS NULL AND t.status = 'done') AS tasks_done,
                (SELECT COUNT(*) FROM {$tasks} t WHERE t.project_id = p.id AND t.archived_at IS NULL AND t.status <> 'done' AND t.due_date < %s) AS tasks_overdue
             FROM {$this->table()} p LEFT JOIN {$clients} c ON c.id = p.client_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY FIELD(p.status, 'active', 'on_hold', 'completed', 'cancelled'), p.due_date IS NULL, p.due_date ASC
             LIMIT %d",
            ...$args
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }

    /** @return list<string> Statuses of the client's active projects. */
    public function statusesForClient(string $clientId): array
    {
        global $wpdb;
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT status FROM {$this->table()} WHERE client_id = %s AND archived_at IS NULL",
            Uuid::toBytes($clientId)
        ));

        return array_values(array_map('strval', $rows ?: []));
    }

    /** @return list<array<string, mixed>> Open projects due on or before $date. */
    public function dueBy(string $date, int $limit): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.*, c.display_name AS client_name FROM {$this->table()} p
             LEFT JOIN {$wpdb->prefix}ccrm_clients c ON c.id = p.client_id
             WHERE p.archived_at IS NULL AND p.status IN ('active', 'on_hold') AND p.due_date IS NOT NULL AND p.due_date <= %s
             ORDER BY p.due_date ASC LIMIT %d",
            $date,
            $limit
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }
}
