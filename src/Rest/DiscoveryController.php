<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Discovery\DiscoveryService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * /clients/{id}/discovery (open questions and links), /discovery/{id}/close
 */
final class DiscoveryController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(private readonly DiscoveryService $discovery = new DiscoveryService())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        register_rest_route($ns, '/clients/' . self::UUID . '/discovery', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->discovery->overview(self::uuidParam($r), $r->get_param('language') === 'en' ? 'en' : 'fr'), 200, 'Client not found.'),
                'permission_callback' => self::can(Capabilities::CLIENTS_READ),
                'args' => ['language' => ['type' => 'string', 'default' => 'fr']],
            ],
            [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->discovery->create(self::uuidParam($r), self::body($r)), 201, 'Client not found.'),
                'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
            ],
        ]);
        register_rest_route($ns, '/discovery/' . self::UUID . '/close', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->discovery->close(self::uuidParam($r)), 200, 'Form not found.'),
            'permission_callback' => self::can(Capabilities::CLIENTS_WRITE),
        ]);
    }
}
