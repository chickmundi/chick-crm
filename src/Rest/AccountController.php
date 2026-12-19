<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\ValidationException;
use ChickCRM\Security\TwoFactor;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * The signed-in user's own security settings: /me/two-factor[/setup|/confirm|/disable|/backup-codes].
 * The owner can require two-step login for everyone: /settings/security.
 */
final class AccountController
{
    use RestHelpers;

    private const FAILURE_LIMIT = 10;

    public function __construct(private readonly TwoFactor $twoFactor = new TwoFactor())
    {
    }

    public function registerRoutes(): void
    {
        $ns = ClientsController::NAMESPACE;
        $self = self::can(Capabilities::ACCESS);
        register_rest_route($ns, '/me/two-factor', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => fn (): WP_REST_Response => new WP_REST_Response($this->twoFactor->status(get_current_user_id())),
            'permission_callback' => $self,
        ]);
        $routes = [
            'setup' => fn (int $id, string $code): array => $this->twoFactor->beginSetup($id),
            'confirm' => fn (int $id, string $code): array => ['backup_codes' => $this->twoFactor->confirmSetup($id, $code)],
            'disable' => function (int $id, string $code): array {
                if ($this->twoFactor->isRequired($id)) {
                    throw new ValidationException(['code' => 'Two-step login is required on this CRM, so it cannot be turned off.']);
                }
                $this->twoFactor->disable($id, $code);
                return $this->twoFactor->status($id);
            },
            'backup-codes' => fn (int $id, string $code): array => ['backup_codes' => $this->twoFactor->regenerateBackupCodes($id, $code)],
        ];
        foreach ($routes as $path => $run) {
            register_rest_route($ns, '/me/two-factor/' . $path, [
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => fn (WP_REST_Request $request): WP_REST_Response|WP_Error => $this->guarded($request, $run),
                'permission_callback' => $self,
            ]);
        }
        register_rest_route($ns, '/settings/security', [
            [
                'methods' => WP_REST_Server::READABLE,
                'callback' => static fn (): WP_REST_Response => new WP_REST_Response(['two_factor_required' => (bool) get_option(TwoFactor::OPTION_REQUIRED, false)]),
                'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE),
            ],
            [
                'methods' => WP_REST_Server::EDITABLE,
                'callback' => [$this, 'updateSettings'],
                'permission_callback' => self::can(Capabilities::SETTINGS_MANAGE),
            ],
        ]);
    }

    public function updateSettings(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = self::body($request);
        if (!is_bool($body['two_factor_required'] ?? null)) {
            return new WP_Error('ccrm_invalid', 'Invalid settings.', ['status' => 422, 'fields' => ['two_factor_required' => 'Use true or false.']]);
        }
        $userId = get_current_user_id();
        if ($body['two_factor_required'] && !$this->twoFactor->isEnabled($userId)) {
            return new WP_Error('ccrm_invalid', 'Turn on two-step login for your own account first.', ['status' => 422, 'fields' => ['two_factor_required' => 'Set it up for yourself first.']]);
        }
        $before = (bool) get_option(TwoFactor::OPTION_REQUIRED, false);
        update_option(TwoFactor::OPTION_REQUIRED, $body['two_factor_required'], false);
        AuditLog::record('settings_updated', 'options', null, ['two_factor_required' => $before], ['two_factor_required' => $body['two_factor_required']]);

        return new WP_REST_Response(['two_factor_required' => $body['two_factor_required']]);
    }

    /**
     * Limits wrong codes per user (10 per 15 minutes) so codes can't be guessed through the API.
     *
     * @param callable(int, string): array<string, mixed> $run
     */
    private function guarded(WP_REST_Request $request, callable $run): WP_REST_Response|WP_Error
    {
        $userId = get_current_user_id();
        $key = 'ccrm_2fa_fail_' . $userId;
        if ((int) get_transient($key) >= self::FAILURE_LIMIT) {
            return new WP_Error('ccrm_throttled', 'Too many wrong codes. Wait 15 minutes and try again.', ['status' => 429]);
        }
        $body = self::body($request);
        $code = is_string($body['code'] ?? null) ? sanitize_text_field($body['code']) : '';
        $response = self::respond(static fn (): array => $run($userId, $code));
        if ($response instanceof WP_Error) {
            set_transient($key, (int) get_transient($key) + 1, 900);
        }

        return $response;
    }

    /**
     * When the owner requires two-step login, CRM data stays locked until the user has set it up.
     * Their own /me routes stay open so they can do that.
     */
    public static function gate(mixed $result, WP_REST_Server $server, WP_REST_Request $request): mixed
    {
        $route = $request->get_route();
        if ($result !== null || !str_starts_with($route, '/' . ClientsController::NAMESPACE . '/')
            || str_starts_with($route, '/' . ClientsController::NAMESPACE . '/me/')) {
            return $result;
        }
        $userId = get_current_user_id();
        if ($userId === 0) {
            return $result;
        }
        $twoFactor = new TwoFactor();
        if ($twoFactor->isRequired($userId) && !$twoFactor->isEnabled($userId)) {
            return new WP_Error('ccrm_2fa_setup_required', 'Set up two-step login to continue.', ['status' => 403]);
        }

        return $result;
    }
}
