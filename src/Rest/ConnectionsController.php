<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Mcp\OAuth;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /me/connections: apps (Claude) connected to the CRM as the signed-in user, and disconnecting them.
 */
final class ConnectionsController
{
    use RestHelpers;

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        register_rest_route($ns, '/me/connections', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => static fn (): WP_REST_Response => new WP_REST_Response([
                'mcp_url' => OAuth::resource(),
                'connections' => (new OAuth())->connections(get_current_user_id()),
            ]),
            'permission_callback' => self::can(Capabilities::ACCESS),
        ]);
        register_rest_route($ns, '/me/connections/(?P<id>[0-9a-fA-F-]{36})', [
            'methods' => WP_REST_Server::DELETABLE,
            'callback' => static function (WP_REST_Request $r): WP_REST_Response|WP_Error {
                return (new OAuth())->revokeConnection(get_current_user_id(), self::uuidParam($r))
                    ? new WP_REST_Response(['revoked' => true])
                    : new WP_Error('ccrm_not_found', 'Connection not found.', ['status' => 404]);
            },
            'permission_callback' => self::can(Capabilities::ACCESS),
        ]);
    }
}
