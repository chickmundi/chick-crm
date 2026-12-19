<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Auth\Capabilities;
use ChickCRM\Website\PageSpeed;
use ChickCRM\Website\WebsiteService;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /research/runs/{id}/website[/read|/speed] and /settings/integrations (the PageSpeed key, which
 * is accepted here but never sent back).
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
        return ['pagespeed' => ['configured' => PageSpeed::keySource() !== null, 'source' => PageSpeed::keySource()]];
    }

    public function updateIntegrations(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = self::body($request);
        if (!array_key_exists('pagespeed_key', $body) || !is_string($body['pagespeed_key'])) {
            return new WP_Error('ccrm_invalid', 'Invalid settings.', ['status' => 422, 'fields' => ['pagespeed_key' => 'Paste the key, or send an empty value to remove it.']]);
        }
        if (PageSpeed::keySource() === 'constant') {
            return new WP_Error('ccrm_invalid', 'The key is set in wp-config.php.', ['status' => 422, 'fields' => ['pagespeed_key' => 'The key is set in wp-config.php and can only be changed there.']]);
        }
        $key = trim($body['pagespeed_key']);
        if ($key !== '' && !PageSpeed::validKey($key)) {
            return new WP_Error('ccrm_invalid', 'Invalid settings.', ['status' => 422, 'fields' => ['pagespeed_key' => 'This does not look like a Google API key.']]);
        }
        $before = self::integrations();
        PageSpeed::saveKey($key);
        // The audit log records that the key changed, never the key.
        AuditLog::record('settings_update', 'ccrm_settings', null, $before, self::integrations());

        return new WP_REST_Response(self::integrations());
    }
}
