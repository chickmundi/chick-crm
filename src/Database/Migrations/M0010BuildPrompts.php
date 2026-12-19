<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * WordPress build prompts. Each row is one version: drafts can be edited, final versions never
 * change. Sections are JSON and each keeps a hash of the data it was built from, so the CRM can
 * tell which sections are out of date when facts change.
 */
final class M0010BuildPrompts implements Migration
{
    public const VERSION = '0010';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}build_prompts (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  project_id binary(16) NULL,
  version smallint unsigned NOT NULL,
  title varchar(200) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'draft',
  sections longtext NOT NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finalized_at datetime NULL,
  finalized_by bigint(20) unsigned NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY client_version (client_id,version),
  KEY project_id (project_id)
) {$charsetCollate};",
        ];
    }
}
