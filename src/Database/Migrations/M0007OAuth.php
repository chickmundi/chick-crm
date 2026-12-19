<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * OAuth clients (Claude registers itself) and tokens for the MCP connection. Only SHA-256 hashes
 * of tokens are stored.
 */
final class M0007OAuth implements Migration
{
    public const VERSION = '0007';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}oauth_clients (
  id binary(16) NOT NULL,
  client_id varchar(64) NOT NULL,
  client_name varchar(200) NOT NULL,
  redirect_uris text NOT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY client_id (client_id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}oauth_tokens (
  id binary(16) NOT NULL,
  client_id varchar(64) NOT NULL,
  user_id bigint(20) unsigned NOT NULL,
  access_hash char(64) NOT NULL,
  refresh_hash char(64) NOT NULL,
  scope varchar(200) NOT NULL,
  access_expires_at datetime NOT NULL,
  refresh_expires_at datetime NOT NULL,
  created_at datetime NOT NULL,
  last_used_at datetime NULL,
  revoked_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY access_hash (access_hash),
  UNIQUE KEY refresh_hash (refresh_hash),
  KEY user_id (user_id)
) {$charsetCollate};",
        ];
    }
}
