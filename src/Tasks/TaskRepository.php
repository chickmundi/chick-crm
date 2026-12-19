<?php

declare(strict_types=1);

namespace ChickCRM\Tasks;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class TaskRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_tasks';
    }

    protected function columns(): array
    {
        return [
            'project_id', 'title', 'description', 'status', 'priority', 'stage_key', 'assignee_id', 'due_date',
            'estimate_min', 'position', 'completed_at', 'created_by', 'created_at', 'updated_at', 'archived_at',
        ];
    }

    protected function uuidColumns(): array
    {
        return ['project_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'assignee_id', 'estimate_min', 'position'];
    }

    /** @return list<array<string, mixed>> */
    public function forProject(string $projectId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE project_id = %s AND archived_at IS NULL
             ORDER BY position ASC, due_date IS NULL, due_date ASC, created_at ASC",
            Uuid::toBytes($projectId)
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }

    /**
     * Open tasks across projects, with project and client names: for Today and the calendar.
     *
     * @return list<array<string, mixed>>
     */
    public function search(?int $assigneeId, ?string $from, ?string $to, bool $includeDone, bool $onlyUndated, int $limit): array
    {
        global $wpdb;
        $projects = $wpdb->prefix . 'ccrm_projects';
        $clients = $wpdb->prefix . 'ccrm_clients';
        $where = ['t.archived_at IS NULL', 'p.archived_at IS NULL', "p.status IN ('active', 'on_hold')"];
        $args = [];
        if ($assigneeId !== null) {
            $where[] = 't.assignee_id = %d';
            $args[] = $assigneeId;
        }
        if (!$includeDone) {
            $where[] = "t.status <> 'done'";
        }
        if ($onlyUndated) {
            $where[] = 't.due_date IS NULL';
        }
        if ($from !== null) {
            $where[] = 't.due_date >= %s';
            $args[] = $from;
        }
        if ($to !== null) {
            $where[] = 't.due_date <= %s';
            $args[] = $to;
        }
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.*, p.name AS project_name, c.display_name AS client_name
             FROM {$this->table()} t
             INNER JOIN {$projects} p ON p.id = t.project_id
             LEFT JOIN {$clients} c ON c.id = p.client_id
             WHERE " . implode(' AND ', $where) . '
             ORDER BY t.due_date IS NULL, t.due_date ASC, FIELD(t.priority, \'urgent\', \'high\', \'normal\', \'low\'), t.position ASC
             LIMIT %d',
            ...$args
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }

    /** @return array{total: int, done: int, next: array<string, mixed>|null} */
    public function progress(string $projectId): array
    {
        global $wpdb;
        $id = Uuid::toBytes($projectId);
        $counts = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(*) AS total, SUM(status = 'done') AS done FROM {$this->table()}
             WHERE project_id = %s AND archived_at IS NULL",
            $id
        ), ARRAY_A) ?: ['total' => 0, 'done' => 0];
        $next = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE project_id = %s AND archived_at IS NULL AND status <> 'done'
             ORDER BY due_date IS NULL, due_date ASC, position ASC LIMIT 1",
            $id
        ), ARRAY_A);

        return [
            'total' => (int) $counts['total'],
            'done' => (int) $counts['done'],
            'next' => is_array($next) ? $this->hydrate($next) : null,
        ];
    }

    public function nextPosition(string $projectId, string $status): int
    {
        global $wpdb;
        $max = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(position) FROM {$this->table()} WHERE project_id = %s AND status = %s AND archived_at IS NULL",
            Uuid::toBytes($projectId),
            $status
        ));

        return $max === null ? 0 : (int) $max + 1;
    }

    /** Places a task at $position within its project's status column, keeping the order dense. */
    public function reorder(string $taskId, string $projectId, string $status, int $position): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE project_id = %s AND status = %s AND archived_at IS NULL AND id <> %s
             ORDER BY position ASC, created_at ASC",
            Uuid::toBytes($projectId),
            $status,
            Uuid::toBytes($taskId)
        )) ?: [];
        $ids = array_values(array_map('strval', $ids));
        $position = max(0, min($position, count($ids)));
        array_splice($ids, $position, 0, [Uuid::toBytes($taskId)]);
        foreach ($ids as $index => $id) {
            $wpdb->update($this->table(), ['position' => $index], ['id' => $id]);
        }
    }
}
