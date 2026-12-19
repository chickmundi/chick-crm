<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Research reports. Each row is one version: drafts can be edited, final versions never change.
 * Sections and the numbered source list are JSON. Only a SHA-256 hash of a share link is stored.
 */
final class M0008Reports implements Migration
{
    public const VERSION = '0008';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}research_reports (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  run_id binary(16) NULL,
  version smallint unsigned NOT NULL,
  language varchar(5) NOT NULL DEFAULT 'en',
  title varchar(200) NOT NULL,
  status varchar(10) NOT NULL DEFAULT 'draft',
  sections longtext NOT NULL,
  sources longtext NOT NULL,
  share_hash char(64) NULL,
  share_expires_at datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  finalized_at datetime NULL,
  finalized_by bigint(20) unsigned NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY client_version (client_id,version),
  KEY share_hash (share_hash)
) {$charsetCollate};",
        ];
    }
}
