<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * Locks down the CRM's WordPress install: it has no public pages and must not be indexed.
 * These rules assume this plugin runs on a dedicated install, never on a public website.
 */
final class Hardening
{
    public function register(): void
    {
        // No XML-RPC (a common brute-force target).
        add_filter('xmlrpc_enabled', '__return_false');

        // Tell search engines to stay away, whatever the Reading setting says.
        add_filter('wp_robots', static function (array $robots): array {
            return ['noindex' => true, 'nofollow' => true];
        });
        add_filter('robots_txt', static fn (): string => "User-agent: *\nDisallow: /\n");

        // Every front-end page requires login. Login, cron and REST (which checks its own permissions) stay reachable.
        add_action('template_redirect', [$this, 'requireLogin'], 1);

        // Hide the user list from anonymous REST callers (prevents username discovery).
        add_filter('rest_endpoints', static function (array $endpoints): array {
            if (!is_user_logged_in()) {
                unset($endpoints['/wp/v2/users'], $endpoints['/wp/v2/users/(?P<id>[\d]+)']);
            }
            return $endpoints;
        });

        // Nothing on this private site may be stored by the Hostinger CDN or browser caches:
        // the host's default rules cache HTML for a week, which would serve stale or private pages.
        add_action('send_headers', static function (): void {
            nocache_headers();
            header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
        });
        add_filter('rest_send_nocache_headers', '__return_true');

        // Generic login errors so attackers can't tell whether a username exists.
        // Only wrong username/password errors are merged, so other messages (throttling) still show.
        add_filter('authenticate', static function (mixed $user): mixed {
            if ($user instanceof \WP_Error
                && array_intersect($user->get_error_codes(), ['invalid_username', 'invalid_email', 'incorrect_password']) !== []) {
                return new \WP_Error('incorrect_password', 'Incorrect login details.');
            }
            return $user;
        }, 99);
    }

    public function requireLogin(): void
    {
        if (is_user_logged_in() || is_robots()) {
            return;
        }
        auth_redirect();
    }
}
