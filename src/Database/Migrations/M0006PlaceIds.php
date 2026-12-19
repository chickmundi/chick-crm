<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Google place IDs on business candidates (the only Google value the CRM keeps; details are
 * fetched again when needed). dbDelta adds the new column to the existing table.
 */
final class M0006PlaceIds implements Migration
{
    public const VERSION = '0006';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}business_candidates (
  id binary(16) NOT NULL,
  run_id binary(16) NOT NULL,
  name varchar(200) NOT NULL,
  address varchar(300) NULL,
  phone varchar(50) NULL,
  website_url varchar(500) NULL,
  maps_url varchar(1000) NULL,
  place_id varchar(300) NULL,
  source_url varchar(1000) NULL,
  note varchar(500) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id)
) {$charsetCollate};",
        ];
    }
}
