<?php

declare(strict_types=1);

// Minimal WordPress helpers for unit tests that build URLs or JSON.
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string
    {
        return 'https://crm.example.test' . ($path !== '' ? '/' . ltrim($path, '/') : '');
    }
}
if (!function_exists('untrailingslashit')) {
    function untrailingslashit(string $value): string
    {
        return rtrim($value, '/\\');
    }
}
