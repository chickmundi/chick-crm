<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Deals\DealRepository;
use ChickCRM\Deals\DealService;
use ChickCRM\Deals\PipelineRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /pipelines, /deals and /deals/{id}/move
 */
final class DealsController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(
        private readonly DealService $service = new DealService(),
        private readonly DealRepository $repository = new DealRepository(),
        private readonly PipelineRepository $pipelines = new PipelineRepository()
    ) {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        register_rest_route($ns, '/pipelines', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (): WP_REST_Response => new WP_REST_Response($this->pipelines->all()),
            'permission_callback' => self::can(Capabilities::CLIENTS_READ),
        ]);
        register_rest_route($ns, '/deals', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'index'],
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
                'args' => [
                    'pipeline_id' => ['type' => 'string', 'default' => ''],
                    'client_id' => ['type' => 'string', 'default' => ''],
                    'search' => ['type' => 'string', 'default' => ''],
                ],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
        ]);
        register_rest_route($ns, '/deals/' . self::UUID, [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'show'],
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
            ],
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'update'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
            [
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => [$this, 'archive'],
                'permission_callback' => self::can(Capabilities::CLIENTS_DELETE),
            ],
        ]);
        register_rest_route($ns, '/deals/' . self::UUID . '/move', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => [$this, 'move'],
            'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
        ]);
    }

    public function index(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $pipelineId = strtolower((string) $request->get_param('pipeline_id'));
        $clientId = strtolower((string) $request->get_param('client_id'));
        foreach (['pipeline_id' => $pipelineId, 'client_id' => $clientId] as $field => $value) {
            if ($value !== '' && !Uuid::isValid($value)) {
                return new WP_Error('ccrm_invalid', 'Invalid filter.', ['status' => 422, 'fields' => [$field => 'Invalid reference.']]);
            }
        }

        return new WP_REST_Response($this->repository->list(
            $pipelineId !== '' ? $pipelineId : null,
            $clientId !== '' ? $clientId : null,
            sanitize_text_field((string) $request->get_param('search')),
            500
        ));
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(function () use ($id): array {
            $deal = $this->repository->find($id);
            if ($deal === null) {
                throw new NotFoundException();
            }
            return $deal;
        }, 200, 'Deal not found.');
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return self::respond(fn (): array => $this->service->create(self::body($request)), 201);
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->service->update($id, self::body($request)), 200, 'Deal not found.');
    }

    public function move(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);
        $body = self::body($request);

        return self::respond(function () use ($id, $body): array {
            $stageId = is_string($body['stage_id'] ?? null) ? strtolower($body['stage_id']) : '';
            if (!Uuid::isValid($stageId)) {
                throw new ValidationException(['stage_id' => 'Choose a stage.']);
            }
            $position = isset($body['position']) && is_numeric($body['position']) ? max(0, (int) $body['position']) : null;
            $lostReason = is_string($body['lost_reason'] ?? null) ? $body['lost_reason'] : null;
            return $this->service->move($id, $stageId, $position, $lostReason);
        }, 200, 'Deal not found.');
    }

    public function archive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->service->archive($id), 200, 'Deal not found.');
    }
}
