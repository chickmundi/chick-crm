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

        // Generic login errors so attackers can't tell whether a username exists.
        add_filter('login_errors', static fn (): string => 'Incorrect login details.');
    }

    public function requireLogin(): void
    {
        if (is_user_logged_in() || is_robots()) {
            return;
        }
        auth_redirect();
    }
}
