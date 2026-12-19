<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\Uuid;
use ChickCRM\Prompts\PromptService;
use WP_REST_Request;
use WP_REST_Server;

/**
 * /prompts[?client_id=], /clients/{id}/prompts, /prompts/{id}[/refresh|/finalize|/copy]
 *
 * Build prompts are project work: reading needs project and client read access, writing needs
 * project write access (team members who build sites can use them).
 */
final class PromptsController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(private readonly PromptService $prompts = new PromptService())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $read = static fn (): bool => current_user_can(Capabilities::ACCESS) && current_user_can(Capabilities::PROJECTS_READ) && current_user_can(Capabilities::CLIENTS_READ);
        $write = static fn (): bool => current_user_can(Capabilities::ACCESS) && current_user_can(Capabilities::PROJECTS_WRITE) && current_user_can(Capabilities::CLIENTS_READ);
        $notFound = 'Prompt not found.';

        register_rest_route($ns, '/prompts', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(function () use ($r): array {
                $clientId = strtolower((string) $r->get_param('client_id'));
                return $this->prompts->list(Uuid::isValid($clientId) ? $clientId : null);
            }, 200, 'Client not found.'),
            'permission_callback' => $read,
            'args' => ['client_id' => ['type' => 'string', 'default' => '']],
        ]);
        register_rest_route($ns, '/clients/' . self::UUID . '/prompts', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->prompts->generate(self::uuidParam($r), self::body($r)), 201, 'Client not found.'),
            'permission_callback' => $write,
        ]);
        register_rest_route($ns, '/prompts/' . self::UUID, [
            ['methods' => WP_REST_Server::READABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->prompts->get(self::uuidParam($r)), 200, $notFound), 'permission_callback' => $read],
            ['methods' => WP_REST_Server::EDITABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->prompts->update(self::uuidParam($r), self::body($r)), 200, $notFound), 'permission_callback' => $write],
            ['methods' => WP_REST_Server::DELETABLE, 'callback' => fn (WP_REST_Request $r) => self::respond(function () use ($r): array {
                $this->prompts->archive(self::uuidParam($r));
                return ['archived' => true];
            }, 200, $notFound), 'permission_callback' => self::can(Capabilities::CLIENTS_DELETE)],
        ]);
        register_rest_route($ns, '/prompts/' . self::UUID . '/refresh', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(function () use ($r): array {
                $keys = self::body($r)['keys'] ?? null;
                return $this->prompts->refresh(self::uuidParam($r), is_array($keys) ? array_values($keys) : null);
            }, 200, $notFound),
            'permission_callback' => $write,
        ]);
        foreach (['finalize', 'copy'] as $action) {
            register_rest_route($ns, '/prompts/' . self::UUID . '/' . $action, [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $action === 'finalize' ? $this->prompts->finalize(self::uuidParam($r)) : $this->prompts->copy(self::uuidParam($r)), $action === 'copy' ? 201 : 200, $notFound),
                'permission_callback' => $write,
            ]);
        }
    }
}
