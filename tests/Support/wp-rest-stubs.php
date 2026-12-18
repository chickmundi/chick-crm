<?php

// Minimal stand-ins for the WordPress functions and classes that route registration touches,
// so permission callbacks can be tested without a WordPress install.

declare(strict_types=1);

namespace {
    if (!class_exists('WP_REST_Server')) {
        class WP_REST_Server
        {
            public const READABLE = 'GET';
            public const CREATABLE = 'POST';
            public const EDITABLE = 'POST, PUT, PATCH';
            public const DELETABLE = 'DELETE';
        }
    }

    if (!function_exists('register_rest_route')) {
        /** @param array<mixed> $args */
        function register_rest_route(string $namespace, string $route, array $args): bool
        {
            $GLOBALS['ccrm_test_routes'][] = ['namespace' => $namespace, 'route' => $route, 'args' => $args];

            return true;
        }
    }

    if (!function_exists('current_user_can')) {
        function current_user_can(string $capability): bool
        {
            return in_array($capability, $GLOBALS['ccrm_test_caps'] ?? [], true);
        }
    }
}
