<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * The CRM's folder also sits under chickservice.com/crm on the same hosting account.
 * Only answer on the site's own host name, so the CRM can't be reached (or cookies set)
 * through the public website's domain.
 */
final class HostGuard
{
    public function register(): void
    {
        // Called from Plugin::boot() on plugins_loaded, before login, admin or REST handling.
        $this->enforce();
    }

    public function enforce(): void
    {
        if (PHP_SAPI === 'cli' || !isset($_SERVER['HTTP_HOST'])) {
            return;
        }
        $home = (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $extra = defined('CCRM_ALLOWED_HOSTS') ? (array) constant('CCRM_ALLOWED_HOSTS') : [];
        if (self::allowed((string) $_SERVER['HTTP_HOST'], $home, $extra)) {
            return;
        }
        status_header(404);
        nocache_headers();
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found.';
        exit;
    }

    /** @param array<mixed> $extra */
    public static function allowed(string $requestHost, string $homeHost, array $extra = []): bool
    {
        $normalize = static fn (string $h): string => rtrim(strtolower((string) preg_replace('/:\d+$/', '', trim($h))), '.');
        $request = $normalize($requestHost);
        if ($request === '' || $homeHost === '') {
            return true;
        }
        foreach (array_merge([$homeHost], $extra) as $host) {
            if (is_string($host) && $request === $normalize($host)) {
                return true;
            }
        }

        return false;
    }
}
