<?php

declare(strict_types=1);

namespace ChickCRM\Admin;

use ChickCRM\Auth\Capabilities;

/**
 * Serves the full-screen React app at /app (and /app/anything for client-side routes).
 * Users without CRM access are sent to the login screen.
 */
final class AppPage
{
    private const QUERY_VAR = 'ccrm_app';

    public function register(): void
    {
        add_action('init', [self::class, 'addRewriteRules']);
        add_filter('query_vars', static function (array $vars): array {
            $vars[] = self::QUERY_VAR;
            return $vars;
        });
        add_action('template_redirect', [$this, 'render']);
        add_action('admin_menu', [$this, 'adminMenuLink']);
    }

    public static function addRewriteRules(): void
    {
        add_rewrite_rule('^app/?(.*)$', 'index.php?' . self::QUERY_VAR . '=1', 'top');
    }

    public function adminMenuLink(): void
    {
        $hook = add_menu_page('Chick CRM', 'Chick CRM', Capabilities::ACCESS, 'chick-crm', static function (): void {
            // Only reached if the redirect below could not run: show a plain link instead of a blank page.
            echo '<div class="wrap"><h1>Chick CRM</h1><p><a class="button button-primary button-hero" href="'
                . esc_url(home_url('/app/')) . '">Open Chick CRM</a></p></div>';
        }, 'dashicons-groups', 2);

        // Redirect before WordPress prints the admin screen; redirecting from the page callback
        // is too late because the admin header has already been sent (that gave a blank page).
        add_action('load-' . $hook, static function (): void {
            wp_safe_redirect(home_url('/app/'));
            exit;
        });
    }

    public function render(): void
    {
        if (get_query_var(self::QUERY_VAR) !== '1') {
            return;
        }
        if (!is_user_logged_in()) {
            auth_redirect();
        }
        if (!current_user_can(Capabilities::ACCESS)) {
            wp_die('You do not have access to the CRM.', 'Access denied', ['response' => 403]);
        }

        nocache_headers();
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: same-origin');

        $assetFile = CCRM_DIR . 'app/build/index.asset.php';
        $asset = is_readable($assetFile) ? require $assetFile : ['dependencies' => [], 'version' => CCRM_VERSION];
        $user = wp_get_current_user();

        $config = [
            'restRoot' => esc_url_raw(rest_url('chick-crm/v1/')),
            'nonce' => wp_create_nonce('wp_rest'),
            'user' => [
                'id' => $user->ID,
                'name' => $user->display_name,
                'capabilities' => array_values(array_filter(
                    Capabilities::all(),
                    static fn (string $cap): bool => current_user_can($cap)
                )),
            ],
            'logoutUrl' => wp_logout_url(home_url('/app/')),
            'version' => CCRM_VERSION,
        ];

        $scriptUrl = CCRM_URL . 'app/build/index.js?ver=' . rawurlencode((string) $asset['version']);
        $styleUrl = CCRM_URL . 'app/build/index.css?ver=' . rawurlencode((string) $asset['version']);
        $configJson = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        // The config travels in a JSON data block (not inline script) so the CSP can forbid inline scripts.
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow">'
            . '<title>Chick CRM</title>'
            . '<link rel="stylesheet" href="' . esc_url($styleUrl) . '">'
            . '</head><body>'
            . '<script type="application/json" id="ccrm-config">' . $configJson . '</script>'
            . '<div id="ccrm-root"></div>'
            . '<script src="' . esc_url($scriptUrl) . '"></script>'
            . '</body></html>';
        exit;
    }
}
