<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Website checks: PageSpeed scores per device and the CRM's own SEO/technical checks.
 */
final class M0005WebsiteAudits implements Migration
{
    public const VERSION = '0005';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}website_audits (
  id binary(16) NOT NULL,
  run_id binary(16) NULL,
  client_id binary(16) NOT NULL,
  url varchar(1000) NOT NULL,
  kind varchar(20) NOT NULL,
  performance tinyint unsigned NULL,
  accessibility tinyint unsigned NULL,
  seo tinyint unsigned NULL,
  best_practices tinyint unsigned NULL,
  metrics longtext NULL,
  findings longtext NULL,
  screenshot mediumtext NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY run_kind (run_id,kind),
  KEY client_id (client_id)
) {$charsetCollate};",
        ];
    }
}
