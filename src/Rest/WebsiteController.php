<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Auth\Capabilities;
use ChickCRM\Integrations\ApiKeys;
use ChickCRM\Website\WebsiteService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /research/runs/{id}/website[/read|/speed] and /settings/integrations (Google keys, which are
 * accepted here but never sent back).
 */
final class WebsiteController
{
    use RestHelpers;

    private const UUID = '(?P<id>[0-9a-fA-F-]{36})';

    public function __construct(private readonly WebsiteService $website = new WebsiteService())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $run = static fn (): bool => current_user_can(Capabilities::ACCESS)
            && current_user_can(Capabilities::RESEARCH_RUN) && current_user_can(Capabilities::CLIENTS_WRITE);

        register_rest_route($ns, '/research/runs/' . self::UUID . '/website', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->website->overview(self::uuidParam($r)), 200, 'Research not found.'),
            'permission_callback' => self::can(Capabilities::CLIENTS_READ),
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID . '/website/read', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->website->read(self::uuidParam($r)), 202, 'Research not found.'),
            'permission_callback' => $run,
        ]);
        register_rest_route($ns, '/research/runs/' . self::UUID . '/website/speed', [
            'methods' => WP_REST_Server::CREATABLE,
            'callback' => fn (WP_REST_Request $r) => self::respond(fn (): array => $this->website->measure(self::uuidParam($r)), 202, 'Research not found.'),
            'permission_callback' => $run,
        ]);
        register_rest_route($ns, '/settings/integrations', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => static fn (): WP_REST_Response => new WP_REST_Response(self::integrations()),
                'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE),
            ],
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateIntegrations'],
                'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function integrations(): array
    {
        return ApiKeys::status();
    }

    /** Body: pagespeed_key and/or places_key; an empty string removes a key saved in Settings. */
    public function updateIntegrations(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = self::body($request);
        $changes = [];
        $errors = [];
        foreach (array_keys(ApiKeys::SERVICES) as $service) {
            $field = $service . '_key';
            if (!array_key_exists($field, $body)) {
                continue;
            }
            if (!is_string($body[$field])) {
                $errors[$field] = 'Paste the key, or send an empty value to remove it.';
                continue;
            }
            $key = trim($body[$field]);
            if (ApiKeys::source($service) === 'constant') {
                $errors[$field] = 'This key is set in wp-config.php and can only be changed there.';
            } elseif ($key !== '' && !ApiKeys::valid($key)) {
                $errors[$field] = 'This does not look like a Google API key.';
            } else {
                $changes[$service] = $key;
            }
        }
        if ($errors !== [] || $changes === []) {
            return new WP_Error('ccrm_invalid', 'Invalid settings.', ['status' => 422, 'fields' => $errors ?: ['pagespeed_key' => 'Nothing to save.']]);
        }
        $before = self::integrations();
        foreach ($changes as $service => $key) {
            ApiKeys::save($service, $key);
        }
        // The audit log records that a key changed, never the key.
        AuditLog::record('settings_update', 'ccrm_settings', null, $before, self::integrations());

        return new WP_REST_Response(self::integrations());
    }
}
