<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Reports\ReportService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * /clients/{id}/reports, /reports/{id}[/refresh|/finalize|/copy|/share]
 */
final class ReportsController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(private readonly ReportService $reports = new ReportService())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $read = self::can(Capabilities::CLIENTS_READ);
        $write = self::can(Capabilities::CLIENTS_WRITE);
        $notFound = 'Report not found.';

        register_rest_route($ns, '/clients/' . self::UUID . '/reports', [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->list(self::uuidParam($r)), 200, 'Client not found.'), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->generate(self::uuidParam($r), self::body($r)), 201, 'Client not found.'), 'permission_callback' => $write],
        ]);
        register_rest_route($ns, '/reports/' . self::UUID, [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->get(self::uuidParam($r)), 200, $notFound), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->update(self::uuidParam($r), self::body($r)), 200, $notFound), 'permission_callback' => $write],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(function () use ($r): array {
                $this->reports->archive(self::uuidParam($r));
                return ['archived' => true];
            }, 200, $notFound), 'permission_callback' => self::can(Capabilities::CLIENTS_DELETE)],
        ]);
        register_rest_route($ns, '/reports/' . self::UUID . '/refresh', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(function () use ($r): array {
                $keys = self::body($r)['keys'] ?? null;
                return $this->reports->refresh(self::uuidParam($r), is_array($keys) ? array_values($keys) : null);
            }, 200, $notFound),
            'permission_callback' => $write,
        ]);
        foreach (['finalize', 'copy'] as $action) {
            register_rest_route($ns, '/reports/' . self::UUID . '/' . $action, [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $action === 'finalize' ? $this->reports->finalize(self::uuidParam($r)) : $this->reports->copy(self::uuidParam($r)), $action === 'copy' ? 201 : 200, $notFound),
                'permission_callback' => $write,
            ]);
        }
        register_rest_route($ns, '/reports/' . self::UUID . '/share', [
            ['methods' => WP_REST_Server::CREATABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->share(self::uuidParam($r)), 200, $notFound), 'permission_callback' => $write],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->reports->unshare(self::uuidParam($r)), 200, $notFound), 'permission_callback' => $write],
        ]);
    }
}
