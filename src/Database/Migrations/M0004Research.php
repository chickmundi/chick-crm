<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Business research: runs and their steps, fetched sources, facts with provenance,
 * business candidates (when a name matches several businesses) and competitors.
 */
final class M0004Research implements Migration
{
    public const VERSION = '0004';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}research_runs (
  id binary(16) NOT NULL,
  client_id binary(16) NOT NULL,
  project_id binary(16) NULL,
  query_name varchar(200) NOT NULL,
  query_location varchar(200) NULL,
  website_url varchar(500) NULL,
  status varchar(30) NOT NULL DEFAULT 'identifying',
  mode varchar(20) NOT NULL DEFAULT 'manual',
  chosen_candidate_id binary(16) NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  completed_at datetime NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id),
  KEY status (status)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}research_steps (
  id binary(16) NOT NULL,
  run_id binary(16) NOT NULL,
  step_key varchar(30) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'pending',
  attempts smallint unsigned NOT NULL DEFAULT 0,
  message varchar(500) NULL,
  started_at datetime NULL,
  finished_at datetime NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY run_step (run_id,step_key)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}sources (
  id binary(16) NOT NULL,
  run_id binary(16) NULL,
  kind varchar(20) NOT NULL,
  url varchar(1000) NULL,
  title varchar(300) NULL,
  http_status smallint unsigned NULL,
  content_hash char(64) NULL,
  content_text mediumtext NULL,
  fetched_at datetime NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id),
  KEY url (url(191))
) {$charsetCollate};",
            "CREATE TABLE {$prefix}facts (
  id binary(16) NOT NULL,
  subject_type varchar(20) NOT NULL,
  subject_id binary(16) NOT NULL,
  run_id binary(16) NULL,
  field_key varchar(60) NOT NULL,
  value text NOT NULL,
  source_id binary(16) NULL,
  source_type varchar(20) NOT NULL,
  source_url varchar(1000) NULL,
  evidence_quote text NULL,
  confidence varchar(10) NOT NULL,
  status varchar(25) NOT NULL,
  accepted_by bigint(20) unsigned NULL,
  accepted_at datetime NULL,
  superseded_by binary(16) NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY subject (subject_type,subject_id,field_key),
  KEY run_status (run_id,status)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}business_candidates (
  id binary(16) NOT NULL,
  run_id binary(16) NOT NULL,
  name varchar(200) NOT NULL,
  address varchar(300) NULL,
  phone varchar(50) NULL,
  website_url varchar(500) NULL,
  maps_url varchar(1000) NULL,
  source_url varchar(1000) NULL,
  note varchar(500) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY run_id (run_id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}competitors (
  id binary(16) NOT NULL,
  run_id binary(16) NULL,
  client_id binary(16) NOT NULL,
  name varchar(200) NOT NULL,
  website_url varchar(500) NULL,
  reason varchar(500) NULL,
  source_url varchar(1000) NULL,
  status varchar(20) NOT NULL DEFAULT 'suggested',
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY client_id (client_id,status)
) {$charsetCollate};",
        ];
    }
}
