<?php

declare(strict_types=1);

namespace ChickCRM\Integrations;

use ChickCRM\Security\SecretBox;

/**
 * Keys for free Google services. Each comes from a wp-config.php constant, or from Settings where it
 * is stored encrypted. Keys are only ever used server-side and never sent to the browser.
 */
final class ApiKeys
{
    public const SERVICES = [
        'pagespeed' => ['constant' => 'CCRM_PAGESPEED_API_KEY', 'option' => 'ccrm_pagespeed_key'],
        'places' => ['constant' => 'CCRM_PLACES_API_KEY', 'option' => 'ccrm_places_key'],
    ];

    /** "constant", "settings" or null when no key is set. */
    public static function source(string $service): ?string
    {
        $def = self::SERVICES[$service] ?? null;
        if ($def === null) {
            return null;
        }
        if (defined($def['constant']) && is_string(constant($def['constant'])) && constant($def['constant']) !== '') {
            return 'constant';
        }
        $stored = get_option($def['option']);

        return is_string($stored) && $stored !== '' ? 'settings' : null;
    }

    public static function get(string $service): ?string
    {
        $source = self::source($service);
        if ($source === 'constant') {
            return (string) constant(self::SERVICES[$service]['constant']);
        }
        if ($source === 'settings') {
            return SecretBox::fromSalts($service)->open((string) get_option(self::SERVICES[$service]['option']));
        }

        return null;
    }

    public static function valid(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{30,60}$/', $key) === 1;
    }

    /** Saves the key kept in Settings; an empty string removes it. */
    public static function save(string $service, string $key): void
    {
        $option = self::SERVICES[$service]['option'];
        if ($key === '') {
            delete_option($option);
            return;
        }
        update_option($option, SecretBox::fromSalts($service)->seal($key), false);
    }

    /** @return array<string, array{configured: bool, source: ?string}> */
    public static function status(): array
    {
        $out = [];
        foreach (array_keys(self::SERVICES) as $service) {
            $source = self::source($service);
            $out[$service] = ['configured' => $source !== null, 'source' => $source];
        }

        return $out;
    }
}
