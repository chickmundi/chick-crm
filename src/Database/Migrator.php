<?php

declare(strict_types=1);

namespace ChickCRM\Database;

use ChickCRM\Database\Migrations\Migration;
use ChickCRM\Database\Migrations\M0001Core;

/**
 * Runs schema migrations in order and records the applied version.
 * Migrations are append-only: a shipped migration is never edited.
 */
final class Migrator
{
    public const OPTION_VERSION = 'ccrm_schema_version';

    /** @return list<class-string<Migration>> */
    public static function migrations(): array
    {
        return [
            M0001Core::class,
        ];
    }

    public static function latestVersion(): string
    {
        $all = self::migrations();

        return $all[count($all) - 1]::VERSION;
    }

    public function migrate(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $current = (string) get_option(self::OPTION_VERSION, '0000');
        $prefix = $wpdb->prefix . 'ccrm_';
        $charset = $wpdb->get_charset_collate();

        foreach (self::migrations() as $class) {
            if (strcmp($class::VERSION, $current) <= 0) {
                continue;
            }
            foreach ((new $class())->statements($prefix, $charset) as $sql) {
                dbDelta($sql);
            }
            update_option(self::OPTION_VERSION, $class::VERSION, false);
            $current = $class::VERSION;
        }
    }
}
