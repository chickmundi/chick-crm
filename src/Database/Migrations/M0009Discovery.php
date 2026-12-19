<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Discovery forms: a private link where a client answers only the questions the CRM cannot answer
 * yet. The questions (and any suggested answers) are fixed when the link is made. Only a SHA-256
 * hash of the link is stored.
 */
final class M0009Discovery implements Migration
{
    public const VERSION = '0009';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}discovery_forms (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  token_hash char(64) NOT NULL,
  language varchar(5) NOT NULL DEFAULT 'fr',
  questions longtext NOT NULL,
  status varchar(12) NOT NULL DEFAULT 'open',
  expires_at datetime NOT NULL,
  answered_count smallint unsigned NOT NULL DEFAULT 0,
  submitted_at datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY token_hash (token_hash),
  KEY client_id (client_id)
) {$charsetCollate};",
        ];
    }
}
