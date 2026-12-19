<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Deals\DealRepository;
use ChickCRM\Tasks\TaskRepository;

/**
 * Business rules for projects: creation from a type's template, progress and current stage
 * worked out from tasks, and the client's lifecycle stage once work starts or ends.
 */
final class ProjectService
{
    public function __construct(
        private readonly ProjectRepository $repository = new ProjectRepository(),
        private readonly ProjectValidator $validator = new ProjectValidator(),
        private readonly ProjectTypeRepository $types = new ProjectTypeRepository(),
        private readonly ClientRepository $clients = new ClientRepository(),
        private readonly TaskRepository $tasks = new TaskRepository()
    ) {
    }

    /**
     * Creates a project. With a type, its workflow stages and starter tasks are copied in, with
     * due dates counted from the start date. A project can start from a deal (deal_id).
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $deal = null;
        if (is_string($input['deal_id'] ?? null) && Uuid::isValid($input['deal_id'])) {
            $deal = (new DealRepository())->find($input['deal_id']);
            if ($deal !== null) {
                $input += ['client_id' => $deal['client_id'], 'name' => $deal['title']];
                if (!isset($input['budget']) && $deal['value'] !== null) {
                    $input['budget'] = $deal['value']['amount'];
                    $input['currency'] = $deal['currency'];
                }
            }
        }
        $client = is_string($input['client_id'] ?? null) && Uuid::isValid($input['client_id'])
            ? $this->clients->find($input['client_id']) : null;
        if (!isset($input['currency']) && $client !== null) {
            $input['currency'] = $client['default_currency'];
        }

        $result = $this->validator->validate($input, true);
        $errors = $result['errors'];
        $data = $result['data'];
        if (!isset($errors['client_id']) && ($client === null || $client['archived_at'] !== null)) {
            $errors['client_id'] = 'Client not found.';
        }
        if (isset($data['deal_id']) && ($deal === null || $deal['archived_at'] !== null)) {
            $errors['deal_id'] = 'Deal not found.';
        } elseif ($deal !== null && $client !== null && $deal['client_id'] !== $client['id']) {
            $errors['deal_id'] = 'That deal belongs to another client.';
        }
        $type = null;
        if (is_string($data['type_id'] ?? null)) {
            $type = $this->types->find((string) $data['type_id']);
            if ($type === null) {
                $errors['type_id'] = 'Project type not found.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = current_time('mysql', true);
        $today = gmdate('Y-m-d');
        $start = is_string($data['start_date'] ?? null) ? (string) $data['start_date'] : $today;
        /** @var array{stages?: list<array{key: string, name: string}>, tasks?: list<array{stage: string, title: string, offset_days: int}>} $template */
        $template = $type['template'] ?? [];
        $stages = $template['stages'] ?? [];
        $id = Uuid::v7();
        $managerId = $data['manager_id'] ?? (get_current_user_id() ?: null);
        $this->repository->insert($id, array_merge($data, [
            'status' => $data['status'] ?? 'active',
            'priority' => $data['priority'] ?? 'normal',
            'start_date' => $start,
            'stages' => (string) wp_json_encode($stages),
            'stage_key' => $stages[0]['key'] ?? null,
            'manager_id' => $managerId,
            'currency' => $data['currency'] ?? 'CAD',
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]));

        foreach ($template['tasks'] ?? [] as $position => $task) {
            $this->tasks->insert(Uuid::v7(), [
                'project_id' => $id,
                'title' => mb_substr($task['title'], 0, 255),
                'status' => 'todo',
                'priority' => 'normal',
                'stage_key' => $task['stage'],
                // Template tasks start with the project manager, so they show up in someone's Today view.
                'assignee_id' => $managerId,
                'due_date' => self::addDays($start, $task['offset_days']),
                'position' => $position,
                'created_by' => get_current_user_id() ?: null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $this->refreshProgress($id, false);

        $project = $this->repository->find($id) ?? [];
        AuditLog::record('create', 'ccrm_projects', $id, null, $project);
        ActivityService::system('project', $id, 'project_created', sprintf(
            'Project started: %s%s',
            $project['name'] ?? '',
            $type !== null ? sprintf(' (%s, %d tasks)', $type['name'], count($template['tasks'] ?? [])) : ''
        ));
        ActivityService::system('client', (string) $project['client_id'], 'project_created', sprintf('Project started: %s', $project['name'] ?? ''));
        $this->syncClientLifecycle((string) $project['client_id']);

        return $project;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->activeOrFail($id);
        if (array_key_exists('budget', $input) && !isset($input['currency'])) {
            $input['currency'] = $before['currency'];
        }
        $result = $this->validator->validate($input, false);
        $errors = $result['errors'];
        $data = $result['data'];
        foreach (['client_id', 'deal_id', 'type_id'] as $fixed) {
            if (array_key_exists($fixed, $data) && $data[$fixed] !== $before[$fixed]) {
                $errors[$fixed] = 'This cannot be changed after the project is created.';
            }
        }
        $start = $data['start_date'] ?? $before['start_date'];
        $due = $data['due_date'] ?? $before['due_date'];
        if (is_string($start) && is_string($due) && $due < $start && !isset($errors['due_date'])) {
            $errors['due_date'] = 'The due date is before the start date.';
        }
        if (isset($data['stage_key']) && $before['stages'] !== []
            && !in_array($data['stage_key'], array_column($before['stages'], 'key'), true)) {
            $errors['stage_key'] = 'Unknown stage for this project.';
        }
        if (isset($data['currency']) && $data['currency'] !== $before['currency']
            && !array_key_exists('budget_minor', $data) && $before['budget_minor'] !== null) {
            $errors['budget'] = 'Enter the budget again in the new currency.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = current_time('mysql', true);
        $data['updated_at'] = $now;
        if (isset($data['status']) && $data['status'] !== $before['status']) {
            $data['completed_at'] = in_array($data['status'], ['completed', 'cancelled'], true) ? $now : null;
        }
        $this->repository->update($id, $data);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('update', 'ccrm_projects', $id, $before, $after);

        if ($after['status'] !== $before['status']) {
            $label = ucfirst(str_replace('_', ' ', (string) $after['status']));
            ActivityService::system('project', $id, 'project_status_changed', sprintf('Project %s: %s', strtolower($label), $after['name']));
            ActivityService::system('client', (string) $after['client_id'], 'project_status_changed', sprintf('Project %s: %s', strtolower($label), $after['name']));
            $this->syncClientLifecycle((string) $after['client_id']);
        }

        return $after;
    }

    /** @return array<string, mixed> */
    public function archive(string $id): array
    {
        $before = $this->activeOrFail($id);
        $now = current_time('mysql', true);
        $this->repository->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('archive', 'ccrm_projects', $id, $before, $after);
        $this->syncClientLifecycle((string) $before['client_id']);

        return $after;
    }

    /**
     * Recomputes progress %, the next action (first open task) and the current workflow stage
     * (the earliest stage that still has open tasks).
     */
    public function refreshProgress(string $projectId, bool $touch = true): void
    {
        $project = $this->repository->find($projectId);
        if ($project === null) {
            return;
        }
        $progress = $this->tasks->progress($projectId);
        $changes = [
            'progress_pct' => ProgressCalculator::percent($progress['done'], $progress['total']),
            'next_action' => $progress['next'] !== null ? mb_substr((string) $progress['next']['title'], 0, 255) : null,
        ];
        $stageKeys = array_column($project['stages'], 'key');
        if ($stageKeys !== []) {
            $openStages = [];
            foreach ($this->tasks->forProject($projectId) as $task) {
                if ($task['status'] !== 'done' && is_string($task['stage_key'])) {
                    $openStages[] = $task['stage_key'];
                }
            }
            $changes['stage_key'] = ProgressCalculator::currentStage($stageKeys, $openStages);
        }
        if ($touch) {
            $changes['updated_at'] = current_time('mysql', true);
        }
        $this->repository->update($projectId, $changes);
        if (isset($changes['stage_key']) && $changes['stage_key'] !== $project['stage_key'] && $touch) {
            $names = array_column($project['stages'], 'name', 'key');
            ActivityService::system('project', $projectId, 'project_stage_changed', sprintf(
                'Now in %s',
                $names[$changes['stage_key']] ?? $changes['stage_key']
            ));
        }
    }

    /** Moves the client to "active project" when work starts, and to "completed" when it all ends. */
    private function syncClientLifecycle(string $clientId): void
    {
        $client = $this->clients->find($clientId);
        if ($client === null || $client['lifecycle_override']) {
            return;
        }
        $derived = ProgressCalculator::clientStage(
            (string) $client['lifecycle_stage'],
            $this->repository->statusesForClient($clientId)
        );
        if ($derived === null || $derived === $client['lifecycle_stage']) {
            return;
        }
        $this->clients->update($clientId, ['lifecycle_stage' => $derived, 'updated_at' => current_time('mysql', true)]);
        AuditLog::record('derive_lifecycle', 'ccrm_clients', $clientId,
            ['lifecycle_stage' => $client['lifecycle_stage']],
            ['lifecycle_stage' => $derived]
        );
        ActivityService::system('client', $clientId, 'lifecycle_changed', sprintf(
            'Stage changed to %s (from projects)',
            ucfirst(str_replace('_', ' ', $derived))
        ));
    }

    /** @return array<string, mixed> */
    private function activeOrFail(string $id): array
    {
        $project = $this->repository->find($id);
        if ($project === null || $project['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $project;
    }

    private static function addDays(string $date, int $days): string
    {
        return (new \DateTimeImmutable($date, new \DateTimeZone('UTC')))->modify(sprintf('%+d days', $days))->format('Y-m-d');
    }
}
