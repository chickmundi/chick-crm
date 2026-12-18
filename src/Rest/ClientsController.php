<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Clients\ClientService;
use ChickCRM\Clients\ClientValidator;
use ChickCRM\Clients\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /wp-json/chick-crm/v1/clients
 */
final class ClientsController
{
    public const NAMESPACE = 'chick-crm/v1';

    public function __construct(
        private readonly ClientService $service = new ClientService(),
        private readonly ClientRepository $repository = new ClientRepository()
    ) {
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, '/clients', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'index'],
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
                'args' => [
                    'search' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
                    'stage' => ['type' => 'string', 'enum' => ClientValidator::LIFECYCLE_STAGES],
                    'include_archived' => ['type' => 'boolean', 'default' => false],
                    'page' => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
                    'per_page' => ['type' => 'integer', 'default' => 50, 'minimum' => 1, 'maximum' => 200],
                ],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
        ]);

        register_rest_route(self::NAMESPACE, '/clients/(?P<id>[0-9a-fA-F-]{36})', [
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
    }

    /** Permission callbacks: logged-in user with CRM access and the specific capability. */
    public static function can(string $capability): callable
    {
        return static fn (): bool => current_user_can(Capabilities::ACCESS) && current_user_can($capability);
    }

    public function index(WP_REST_Request $request): WP_REST_Response
    {
        $page = (int) $request->get_param('page');
        $perPage = (int) $request->get_param('per_page');
        $stage = $request->get_param('stage');

        $result = $this->repository->search(
            (string) $request->get_param('search'),
            is_string($stage) && $stage !== '' ? $stage : null,
            (bool) $request->get_param('include_archived'),
            $page,
            $perPage
        );

        $response = new WP_REST_Response($result['items']);
        $response->header('X-WP-Total', (string) $result['total']);
        $response->header('X-WP-TotalPages', (string) max(1, (int) ceil($result['total'] / $perPage)));

        return $response;
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        if (!Uuid::isValid($id)) {
            return self::notFound();
        }
        $client = $this->repository->find($id);

        return $client !== null ? new WP_REST_Response($client) : self::notFound();
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($this->service->create(self::body($request)), 201);
        } catch (ValidationException $e) {
            return self::invalid($e);
        }
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        if (!Uuid::isValid($id)) {
            return self::notFound();
        }
        try {
            return new WP_REST_Response($this->service->update($id, self::body($request)));
        } catch (ValidationException $e) {
            return self::invalid($e);
        } catch (NotFoundException) {
            return self::notFound();
        }
    }

    public function archive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = (string) $request->get_param('id');
        if (!Uuid::isValid($id)) {
            return self::notFound();
        }
        try {
            return new WP_REST_Response($this->service->archive($id));
        } catch (NotFoundException) {
            return self::notFound();
        }
    }

    /** @return array<string, mixed> */
    private static function body(WP_REST_Request $request): array
    {
        // Core returns null when the body is not JSON, despite the documented array type.
        /** @var mixed $json */
        $json = $request->get_json_params();

        return is_array($json) ? $json : [];
    }

    private static function notFound(): WP_Error
    {
        return new WP_Error('ccrm_not_found', 'Client not found.', ['status' => 404]);
    }

    private static function invalid(ValidationException $e): WP_Error
    {
        return new WP_Error('ccrm_invalid', $e->getMessage(), ['status' => 422, 'fields' => $e->errors]);
    }
}
