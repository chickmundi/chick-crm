<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\ValidationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Timelines: GET /{clients|deals|contacts}/{id}/timeline and POST to log a note, call or meeting.
 */
final class ActivitiesController
{
    use RestHelpers;

    private const SUBJECTS = ['clients' => 'client', 'deals' => 'deal', 'contacts' => 'contact', 'projects' => 'project'];

    public function __construct(
        private readonly ActivityService $service = new ActivityService()
    ) {
    }

    public function registerRoutes(): void
    {
        foreach (self::SUBJECTS as $collection => $type) {
            $read = $type === 'project' ? Capabilities::PROJECTS_READ : Capabilities::CLIENTS_READ;
            $write = $type === 'project' ? Capabilities::PROJECTS_WRITE : Capabilities::CLIENTS_WRITE;
            register_rest_route(ClientsController::NAMESPACE, '/' . $collection . '/(?P<id>[0-9a-fA-F-]{36})/timeline', [
                [
                    'methods' => WP_REST_Server::READABLE,
                    'callback' => fn (WP_REST_Request $r): WP_REST_Response|WP_Error => $this->index($type, $r),
                    'permission_callback' => self::can($read),
                    'args' => [
                        'limit' => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200],
                        'before' => ['type' => 'string', 'default' => ''],
                    ],
                ],
                [
                    'methods' => WP_REST_Server::CREATABLE,
                    'callback' => fn (WP_REST_Request $r): WP_REST_Response|WP_Error => $this->create($type, $r),
                    'permission_callback' => self::can($write),
                ],
            ]);
        }
    }

    private function index(string $type, WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);
        $limit = (int) $request->get_param('limit');
        $before = (string) $request->get_param('before');

        return self::respond(function () use ($type, $id, $limit, $before): array {
            if ($before !== '' && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $before) !== 1) {
                throw new ValidationException(['before' => 'Use the occurred_at value of the last entry.']);
            }
            $cursor = $before !== '' ? $before : null;
            return $type === 'client'
                ? $this->service->clientTimeline($id, $limit, $cursor)
                : $this->service->timeline($type, $id, $limit, $cursor);
        }, 200, 'Record not found.');
    }

    private function create(string $type, WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->service->log($type, $id, self::body($request)), 201, 'Record not found.');
    }
}
