<?php

declare(strict_types=1);

namespace ChickCRM\Database;

use ChickCRM\Database\Migrations\Migration;
use ChickCRM\Database\Migrations\M0001Core;
use ChickCRM\Database\Migrations\M0002Deals;
use ChickCRM\Database\Migrations\M0003Projects;
use ChickCRM\Database\Migrations\M0004Research;
use ChickCRM\Database\Migrations\M0005WebsiteAudits;
use ChickCRM\Database\Migrations\M0006PlaceIds;
use ChickCRM\Database\Migrations\M0007OAuth;
use ChickCRM\Database\Migrations\M0008Reports;
use ChickCRM\Database\Migrations\M0009Discovery;
use ChickCRM\Database\Migrations\M0010BuildPrompts;
use ChickCRM\Database\Migrations\M0011Finance;
use ChickCRM\Database\Migrations\SeedsData;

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
            M0002Deals::class,
            M0003Projects::class,
            M0004Research::class,
            M0005WebsiteAudits::class,
            M0006PlaceIds::class,
            M0007OAuth::class,
            M0008Reports::class,
            M0009Discovery::class,
            M0010BuildPrompts::class,
            M0011Finance::class,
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
            $migration = new $class();
            foreach ($migration->statements($prefix, $charset) as $sql) {
                dbDelta($sql);
                // dbDelta does not report failures: check the table is really there before moving on,
                // so a failed migration is retried on the next page load instead of being skipped.
                if (preg_match('/^\\s*CREATE TABLE\\s+(\\S+)/i', $sql, $m) === 1
                    && $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $m[1])) !== $m[1]) {
                    error_log(sprintf('Chick CRM: migration %s could not create %s: %s', $class::VERSION, $m[1], $wpdb->last_error));
                    return;
                }
            }
            if ($migration instanceof SeedsData) {
                $migration->seed($wpdb, $prefix);
            }
            update_option(self::OPTION_VERSION, $class::VERSION, false);
            $current = $class::VERSION;
        }
    }
}
