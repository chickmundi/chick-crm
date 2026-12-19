<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Projects\ProjectRepository;
use ChickCRM\Projects\ProjectService;
use ChickCRM\Projects\ProjectTypeRepository;
use ChickCRM\Projects\ProjectValidator;
use ChickCRM\Tasks\TaskRepository;
use ChickCRM\Tasks\TaskService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /project-types, /projects, /projects/{id}/tasks, /tasks, /tasks/{id}/move
 */
final class ProjectsController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(
        private readonly ProjectService $projects = new ProjectService(),
        private readonly ProjectRepository $projectRepository = new ProjectRepository(),
        private readonly TaskService $tasks = new TaskService(),
        private readonly TaskRepository $taskRepository = new TaskRepository()
    ) {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $read = self::can(Capabilities::PROJECTS_READ);
        $write = self::can(Capabilities::PROJECTS_WRITE);

        register_rest_route($ns, '/project-types', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => static fn (): WP_REST_Response => new WP_REST_Response((new ProjectTypeRepository())->all()),
            'permission_callback' => $read,
        ]);
        register_rest_route($ns, '/projects', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'index'],
                'permission_callback' => $read,
                'args' => [
                    'client_id' => ['type' => 'string', 'default' => ''],
                    'status' => ['type' => 'string', 'default' => ''],
                    'search' => ['type' => 'string', 'default' => ''],
                    'mine' => ['type' => 'boolean', 'default' => false],
                ],
            ],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'create'], 'permission_callback' => $write],
        ]);
        register_rest_route($ns, '/projects/' . self::UUID, [
            ['methods' => WP_REST_Server::READABLE, 'callback' => [$this, 'show'], 'permission_callback' => $read],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => [$this, 'update'], 'permission_callback' => $write],
            [
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => [$this, 'archive'],
                'permission_callback' => self::can(Capabilities::CLIENTS_DELETE),
            ],
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/tasks', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'projectTasks'],
            'permission_callback' => $read,
        ]);
        register_rest_route($ns, '/tasks', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'taskIndex'],
                'permission_callback' => $read,
                'args' => [
                    'assignee' => ['type' => 'string', 'default' => ''],
                    'from' => ['type' => 'string', 'default' => ''],
                    'to' => ['type' => 'string', 'default' => ''],
                    'include_done' => ['type' => 'boolean', 'default' => false],
                ],
            ],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => [$this, 'createTask'], 'permission_callback' => $write],
        ]);
        register_rest_route($ns, '/tasks/' . self::UUID, [
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => [$this, 'updateTask'], 'permission_callback' => $write],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => [$this, 'archiveTask'], 'permission_callback' => $write],
        ]);
        register_rest_route($ns, '/tasks/' . self::UUID . '/move', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'moveTask'],
            'permission_callback' => $write,
        ]);
    }

    public function index(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $clientId = strtolower((string) $request->get_param('client_id'));
        $status = (string) $request->get_param('status');
        if ($clientId !== '' && !Uuid::isValid($clientId)) {
            return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => ['client_id' => 'Invalid reference.']]);
        }
        if ($status !== '' && !in_array($status, ProjectValidator::STATUSES, true)) {
            return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => ['status' => 'Unknown status.']]);
        }

        return new WP_REST_Response($this->projectRepository->list(
            $clientId !== '' ? $clientId : null,
            $status !== '' ? $status : null,
            sanitize_text_field((string) $request->get_param('search')),
            $request->get_param('mine') ? get_current_user_id() : null,
            500
        ));
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(function () use ($id): array {
            $project = $this->projectRepository->find($id);
            if ($project === null) {
                throw new NotFoundException();
            }
            return $project;
        }, 200, 'Project not found.');
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return self::respond(fn (): array => $this->projects->create(self::body($request)), 201);
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->projects->update($id, self::body($request)), 200, 'Project not found.');
    }

    public function archive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->projects->archive($id), 200, 'Project not found.');
    }

    public function projectTasks(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(function () use ($id): array {
            if ($this->projectRepository->find($id) === null) {
                throw new NotFoundException();
            }
            return $this->taskRepository->forProject($id);
        }, 200, 'Project not found.');
    }

    /** Tasks across projects. assignee=me|<user id>, from/to are YYYY-MM-DD due-date bounds. */
    public function taskIndex(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return self::respond(function () use ($request): array {
            $assignee = (string) $request->get_param('assignee');
            $assigneeId = match (true) {
                $assignee === '' => null,
                $assignee === 'me' => get_current_user_id(),
                ctype_digit($assignee) => (int) $assignee,
                default => throw new ValidationException(['assignee' => 'Use "me" or a user id.']),
            };
            $dates = [];
            foreach (['from', 'to'] as $key) {
                $value = (string) $request->get_param($key);
                if ($value !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
                    throw new ValidationException([$key => 'Use a date like 2027-01-31.']);
                }
                $dates[$key] = $value !== '' ? $value : null;
            }
            return $this->taskRepository->search(
                $assigneeId,
                $dates['from'],
                $dates['to'],
                (bool) $request->get_param('include_done'),
                false,
                1000
            );
        });
    }

    public function createTask(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return self::respond(fn (): array => $this->tasks->create(self::body($request)), 201);
    }

    public function updateTask(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->tasks->update($id, self::body($request)), 200, 'Task not found.');
    }

    public function moveTask(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);
        $body = self::body($request);

        return self::respond(function () use ($id, $body): array {
            $status = is_string($body['status'] ?? null) ? $body['status'] : '';
            $position = isset($body['position']) && is_numeric($body['position']) ? max(0, (int) $body['position']) : null;
            return $this->tasks->move($id, $status, $position);
        }, 200, 'Task not found.');
    }

    public function archiveTask(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->tasks->archive($id), 200, 'Task not found.');
    }
}
