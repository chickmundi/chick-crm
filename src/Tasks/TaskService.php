<?php

declare(strict_types=1);

namespace ChickCRM\Tasks;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Projects\ProjectRepository;
use ChickCRM\Projects\ProjectService;

/**
 * Business rules for tasks. Every write is validated and audited, and keeps the project's
 * progress and next action up to date.
 */
final class TaskService
{
    public function __construct(
        private readonly TaskRepository $repository = new TaskRepository(),
        private readonly TaskValidator $validator = new TaskValidator(),
        private readonly ProjectRepository $projects = new ProjectRepository()
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $result = $this->validator->validate($input, true);
        $errors = $result['errors'];
        $data = $result['data'];
        $project = is_string($data['project_id'] ?? null) ? $this->projects->find((string) $data['project_id']) : null;
        if (!isset($errors['project_id']) && ($project === null || $project['archived_at'] !== null)) {
            $errors['project_id'] = 'Project not found.';
        }
        $this->checkAssignee($data, $errors);
        if ($errors !== [] || $project === null) {
            throw new ValidationException($errors);
        }

        $status = is_string($data['status'] ?? null) ? (string) $data['status'] : 'todo';
        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $this->repository->insert($id, array_merge($data, [
            'status' => $status,
            'stage_key' => $data['stage_key'] ?? $project['stage_key'],
            'position' => $this->repository->nextPosition((string) $project['id'], $status),
            'completed_at' => $status === 'done' ? $now : null,
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]));
        $task = $this->repository->find($id) ?? [];
        AuditLog::record('create', 'ccrm_tasks', $id, null, $task);
        (new ProjectService())->refreshProgress((string) $project['id']);

        return $task;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->activeOrFail($id);
        $result = $this->validator->validate($input, false);
        $errors = $result['errors'];
        $data = $result['data'];
        if (isset($data['project_id']) && $data['project_id'] !== $before['project_id']) {
            $errors['project_id'] = 'A task cannot move to another project.';
        }
        $this->checkAssignee($data, $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $statusChanged = isset($data['status']) && $data['status'] !== $before['status'];
        $data['updated_at'] = current_time('mysql', true);
        if ($statusChanged) {
            $data['completed_at'] = $data['status'] === 'done' ? $data['updated_at'] : null;
        }
        $this->repository->update($id, $data);
        if ($statusChanged) {
            $this->repository->reorder($id, (string) $before['project_id'], (string) $data['status'], PHP_INT_MAX);
        }
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('update', 'ccrm_tasks', $id, $before, $after);
        $this->afterStatusChange($before, $after);

        return $after;
    }

    /**
     * Moves a task to a status column and position, e.g. from the board.
     *
     * @return array<string, mixed>
     */
    public function move(string $id, string $status, ?int $position): array
    {
        $before = $this->activeOrFail($id);
        if (!in_array($status, TaskValidator::STATUSES, true)) {
            throw new ValidationException(['status' => 'Choose one of: ' . implode(', ', TaskValidator::STATUSES) . '.']);
        }
        $now = current_time('mysql', true);
        $changes = ['status' => $status, 'updated_at' => $now];
        if ($status !== $before['status']) {
            $changes['completed_at'] = $status === 'done' ? $now : null;
        }
        $this->repository->update($id, $changes);
        $this->repository->reorder($id, (string) $before['project_id'], $status, $position ?? PHP_INT_MAX);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('move', 'ccrm_tasks', $id, $before, $after);
        $this->afterStatusChange($before, $after);

        return $after;
    }

    /** @return array<string, mixed> */
    public function archive(string $id): array
    {
        $before = $this->activeOrFail($id);
        $now = current_time('mysql', true);
        $this->repository->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('archive', 'ccrm_tasks', $id, $before, $after);
        (new ProjectService())->refreshProgress((string) $before['project_id']);

        return $after;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function afterStatusChange(array $before, array $after): void
    {
        $projectId = (string) $before['project_id'];
        if ($before['status'] !== $after['status'] && $after['status'] === 'done') {
            ActivityService::system('project', $projectId, 'task_done', sprintf('Task done: %s', $after['title']));
        }
        (new ProjectService())->refreshProgress($projectId);
    }

    /**
     * @param array<string, string|int|null> $data
     * @param array<string, string> $errors
     */
    private function checkAssignee(array $data, array &$errors): void
    {
        if (isset($data['assignee_id']) && is_int($data['assignee_id'])
            && !user_can($data['assignee_id'], 'ccrm_access')) {
            $errors['assignee_id'] = 'That person has no access to the CRM.';
        }
    }

    /** @return array<string, mixed> */
    private function activeOrFail(string $id): array
    {
        $task = $this->repository->find($id);
        if ($task === null || $task['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $task;
    }
}
