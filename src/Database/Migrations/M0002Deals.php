<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

use ChickCRM\Core\Uuid;

/**
 * Sales pipelines, their stages, and deals.
 * Stages live in a table (not an enum) so David can rename, reorder or add them.
 */
final class M0002Deals implements Migration, SeedsData
{
    public const VERSION = '0002';

    /** Default sales pipeline: [key, name, kind, win probability %]. */
    public const DEFAULT_STAGES = [
        ['lead', 'Lead', 'open', 10],
        ['qualified', 'Qualified', 'open', 25],
        ['discovery', 'Discovery', 'open', 40],
        ['proposal_sent', 'Proposal sent', 'open', 60],
        ['negotiation', 'Negotiation', 'open', 80],
        ['won', 'Won', 'won', 100],
        ['lost', 'Lost', 'lost', 0],
    ];

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}pipelines (
  id binary(16) NOT NULL,
  name varchar(100) NOT NULL,
  is_default tinyint(1) NOT NULL DEFAULT 0,
  position int NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}stages (
  id binary(16) NOT NULL,
  pipeline_id binary(16) NOT NULL,
  stage_key varchar(50) NOT NULL,
  name varchar(100) NOT NULL,
  kind varchar(10) NOT NULL DEFAULT 'open',
  probability tinyint unsigned NOT NULL DEFAULT 0,
  position int NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY pipeline_key (pipeline_id,stage_key),
  KEY pipeline_position (pipeline_id,position)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}deals (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  primary_contact_id binary(16) NULL,
  pipeline_id binary(16) NOT NULL,
  stage_id binary(16) NOT NULL,
  title varchar(200) NOT NULL,
  value_minor bigint NULL,
  currency char(3) NOT NULL DEFAULT 'CAD',
  probability tinyint unsigned NULL,
  expected_close date NULL,
  owner_id bigint(20) unsigned NULL,
  lost_reason varchar(255) NULL,
  notes text NULL,
  position int NOT NULL DEFAULT 0,
  closed_at datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id),
  KEY stage (stage_id,position),
  KEY archived_at (archived_at)
) {$charsetCollate};",
        ];
    }

    public function seed(\wpdb $wpdb, string $prefix): void
    {
        $existing = $wpdb->get_var("SELECT COUNT(*) FROM {$prefix}pipelines");
        if ((int) $existing > 0) {
            return;
        }
        $now = gmdate('Y-m-d H:i:s');
        $pipelineId = Uuid::v7Bytes();
        $wpdb->insert($prefix . 'pipelines', [
            'id' => $pipelineId,
            'name' => 'Sales',
            'is_default' => 1,
            'position' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        foreach (self::DEFAULT_STAGES as $position => [$key, $name, $kind, $probability]) {
            $wpdb->insert($prefix . 'stages', [
                'id' => Uuid::v7Bytes(),
                'pipeline_id' => $pipelineId,
                'stage_key' => $key,
                'name' => $name,
                'kind' => $kind,
                'probability' => $probability,
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
