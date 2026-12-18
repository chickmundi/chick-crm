<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * A migration that also inserts default configuration rows (never sample business data).
 * seed() runs once, right after the migration's tables exist, and must be safe to re-run.
 */
interface SeedsData
{
    public function seed(\wpdb $wpdb, string $prefix): void;
}
