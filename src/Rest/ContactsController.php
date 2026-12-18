<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Contacts\ContactRepository;
use ChickCRM\Contacts\ContactService;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /contacts and /clients/{id}/contacts
 */
final class ContactsController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(
        private readonly ContactService $service = new ContactService(),
        private readonly ContactRepository $repository = new ContactRepository()
    ) {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        register_rest_route($ns, '/contacts', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'index'],
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
                'args' => ['search' => ['type' => 'string', 'default' => '']] + self::paging(),
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => [$this, 'create'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
        ]);
        register_rest_route($ns, '/contacts/' . self::UUID, [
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
        register_rest_route($ns, '/clients/' . self::UUID . '/contacts', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => [$this, 'forClient'],
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
            ],
        ]);
        register_rest_route($ns, '/clients/' . self::UUID . '/contacts/(?P<contact_id>[0-9a-fA-F-]{36})', [
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'link'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
            [
                'methods' => WP_REST_Server::DELETABLE,
                'callback' => [$this, 'unlink'],
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
        ]);
    }

    public function index(WP_REST_Request $request): WP_REST_Response
    {
        $perPage = (int) $request->get_param('per_page');
        $result = $this->repository->search(
            sanitize_text_field((string) $request->get_param('search')),
            null,
            (int) $request->get_param('page'),
            $perPage
        );
        $response = new WP_REST_Response($result['items']);
        $response->header('X-WP-Total', (string) $result['total']);
        $response->header('X-WP-TotalPages', (string) max(1, (int) ceil($result['total'] / $perPage)));

        return $response;
    }

    public function forClient(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $clientId = self::uuidParam($request);

        return self::respond(function () use ($clientId): array {
            if (!Uuid::isValid($clientId)) {
                throw new NotFoundException();
            }
            return $this->repository->search('', $clientId, 1, 200)['items'];
        }, 200, 'Client not found.');
    }

    public function show(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(function () use ($id): array {
            $contact = $this->repository->find($id);
            if ($contact === null) {
                throw new NotFoundException();
            }
            $contact['client_ids'] = $this->repository->clientIdsFor($id);
            return $contact;
        }, 200, 'Contact not found.');
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        return self::respond(fn (): array => $this->service->create(self::body($request)), 201);
    }

    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->service->update($id, self::body($request)), 200, 'Contact not found.');
    }

    public function archive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $id = self::uuidParam($request);

        return self::respond(fn (): array => $this->service->archive($id), 200, 'Contact not found.');
    }

    public function link(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $clientId = self::uuidParam($request);
        $contactId = self::uuidParam($request, 'contact_id');

        return self::respond(
            fn (): array => $this->service->link($clientId, $contactId, self::body($request)),
            200,
            'Client or contact not found.'
        );
    }

    public function unlink(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $clientId = self::uuidParam($request);
        $contactId = self::uuidParam($request, 'contact_id');

        return self::respond(function () use ($clientId, $contactId): array {
            $this->service->unlink($clientId, $contactId);
            return ['unlinked' => true];
        }, 200, 'Link not found.');
    }
}
