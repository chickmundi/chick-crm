<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

use ChickCRM\Core\Uuid;
use ChickCRM\Projects\DefaultTemplates;

/**
 * Project types (each with a workflow template), projects and tasks.
 */
final class M0003Projects implements Migration, SeedsData
{
    public const VERSION = '0003';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}project_types (
  id binary(16) NOT NULL,
  type_key varchar(50) NOT NULL,
  name varchar(100) NOT NULL,
  description varchar(255) NULL,
  template longtext NOT NULL,
  position int NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY type_key (type_key)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}projects (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  deal_id binary(16) NULL,
  type_id binary(16) NULL,
  name varchar(200) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  stage_key varchar(50) NULL,
  stages longtext NULL,
  priority varchar(10) NOT NULL DEFAULT 'normal',
  manager_id bigint(20) unsigned NULL,
  start_date date NULL,
  due_date date NULL,
  budget_minor bigint NULL,
  currency char(3) NOT NULL DEFAULT 'CAD',
  progress_pct tinyint unsigned NOT NULL DEFAULT 0,
  next_action varchar(255) NULL,
  description text NULL,
  completed_at datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id),
  KEY status (status,due_date),
  KEY archived_at (archived_at)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}tasks (
  id binary(16) NOT NULL,
  project_id binary(16) NOT NULL,
  title varchar(255) NOT NULL,
  description text NULL,
  status varchar(20) NOT NULL DEFAULT 'todo',
  priority varchar(10) NOT NULL DEFAULT 'normal',
  stage_key varchar(50) NULL,
  assignee_id bigint(20) unsigned NULL,
  due_date date NULL,
  estimate_min int unsigned NULL,
  position int NOT NULL DEFAULT 0,
  completed_at datetime NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY project_status (project_id,status,position),
  KEY assignee_due (assignee_id,due_date),
  KEY due_date (due_date)
) {$charsetCollate};",
        ];
    }

    public function seed(\wpdb $wpdb, string $prefix): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $existing = $wpdb->get_col("SELECT type_key FROM {$prefix}project_types") ?: [];
        foreach (DefaultTemplates::all() as $position => $type) {
            if (in_array($type['key'], $existing, true)) {
                continue;
            }
            $wpdb->insert($prefix . 'project_types', [
                'id' => Uuid::v7Bytes(),
                'type_key' => $type['key'],
                'name' => $type['name'],
                'description' => $type['description'],
                'template' => (string) wp_json_encode($type['template']),
                'position' => $position,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }
}
