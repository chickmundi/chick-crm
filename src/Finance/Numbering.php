<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

/**
 * Gap-free document numbers like INV-2027-0001. A number is taken only when a document is sent or
 * issued, never for drafts. The counter row is bumped atomically by MySQL, so two people issuing at
 * the same moment still get different numbers.
 */
final class Numbering
{
    public static function format(string $prefix, int $year, int $n): string
    {
        return sprintf('%s-%d-%04d', $prefix, $year, $n);
    }

    public static function next(string $prefix, int $year): string
    {
        global $wpdb;
        $table = $wpdb->prefix . 'ccrm_counters';
        $name = 'doc:' . $prefix . ':' . $year;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (name, value) VALUES (%s, LAST_INSERT_ID(1)) ON DUPLICATE KEY UPDATE value = LAST_INSERT_ID(value + 1)",
            $name
        ));
        $n = (int) $wpdb->get_var('SELECT LAST_INSERT_ID()');
        if ($n < 1) {
            throw new \RuntimeException('Could not take a document number.');
        }

        return self::format($prefix, $year, $n);
    }
}
