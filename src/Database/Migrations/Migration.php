<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

interface Migration
{
    /** Four-digit, sortable version. Each migration overrides it. */
    public const VERSION = '0000';

    /**
     * CREATE TABLE statements in dbDelta format: one column per line,
     * two spaces after PRIMARY KEY, KEY instead of INDEX.
     *
     * @return list<string>
     */
    public function statements(string $prefix, string $charsetCollate): array;
}
