<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Phase 1 core tables: clients, contacts, their link, the activity timeline and the audit log.
 * Foreign keys are enforced in the service layer (dbDelta does not manage FOREIGN KEY clauses).
 */
final class M0001Core implements Migration
{
    public const VERSION = '0001';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}clients (
  id binary(16) NOT NULL,
  display_name varchar(200) NOT NULL,
  legal_name varchar(200) NULL,
  industry varchar(100) NULL,
  website_url varchar(500) NULL,
  email varchar(200) NULL,
  phone varchar(50) NULL,
  address_line varchar(255) NULL,
  city varchar(100) NULL,
  region varchar(100) NULL,
  country char(2) NULL,
  preferred_language varchar(10) NOT NULL DEFAULT 'en',
  default_currency char(3) NOT NULL DEFAULT 'CAD',
  lifecycle_stage varchar(50) NOT NULL DEFAULT 'new_lead',
  lifecycle_override tinyint(1) NOT NULL DEFAULT 0,
  lead_source varchar(100) NULL,
  account_manager_id bigint(20) unsigned NULL,
  lost_reason varchar(255) NULL,
  description text NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY display_name (display_name),
  KEY lifecycle_stage (lifecycle_stage),
  KEY archived_at (archived_at)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}contacts (
  id binary(16) NOT NULL,
  first_name varchar(100) NULL,
  last_name varchar(100) NULL,
  email varchar(200) NULL,
  phone varchar(50) NULL,
  whatsapp varchar(50) NULL,
  job_title varchar(150) NULL,
  preferred_language varchar(10) NULL,
  consent_email tinyint(1) NOT NULL DEFAULT 0,
  consent_source varchar(255) NULL,
  consent_at datetime NULL,
  notes text NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  KEY email (email)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}client_contacts (
  client_id binary(16) NOT NULL,
  contact_id binary(16) NOT NULL,
  role varchar(100) NULL,
  is_primary tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY  (client_id,contact_id),
  KEY contact_id (contact_id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}activities (
  id binary(16) NOT NULL,
  subject_type varchar(30) NOT NULL,
  subject_id binary(16) NOT NULL,
  kind varchar(30) NOT NULL,
  summary varchar(500) NOT NULL,
  body longtext NULL,
  occurred_at datetime NOT NULL,
  source varchar(30) NOT NULL DEFAULT 'manual',
  external_id varchar(255) NULL,
  verified_by_integration tinyint(1) NOT NULL DEFAULT 0,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY subject (subject_type,subject_id,occurred_at)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}audit_log (
  id binary(16) NOT NULL,
  actor_id bigint(20) unsigned NULL,
  action varchar(50) NOT NULL,
  table_name varchar(64) NOT NULL,
  record_id binary(16) NULL,
  before_data longtext NULL,
  after_data longtext NULL,
  ip varchar(45) NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY record (table_name,record_id),
  KEY created_at (created_at)
) {$charsetCollate};",
        ];
    }
}
