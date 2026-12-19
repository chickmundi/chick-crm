<?php

declare(strict_types=1);

namespace ChickCRM\Database\Migrations;

/**
 * Quotes and invoices (one table, told apart by kind), their payments, and the counters that give
 * issued documents gap-free numbers. Line items (not "lines": a reserved word in MySQL), taxes and the seller and buyer details are JSON
 * snapshots: once a document is sent or issued it never changes, even if rates or details do.
 */
final class M0011Finance implements Migration
{
    public const VERSION = '0011';

    public function statements(string $prefix, string $charsetCollate): array
    {
        return [
            "CREATE TABLE {$prefix}finance_documents (
  id binary(16) NOT NULL,
  kind varchar(10) NOT NULL,
  number varchar(40) NULL,
  client_id binary(16) NOT NULL,
  project_id binary(16) NULL,
  quote_id binary(16) NULL,
  status varchar(12) NOT NULL DEFAULT 'draft',
  language varchar(2) NOT NULL DEFAULT 'fr',
  currency char(3) NOT NULL,
  tax_code varchar(12) NOT NULL DEFAULT 'none',
  title varchar(200) NULL,
  issue_date date NULL,
  due_date date NULL,
  line_items longtext NOT NULL,
  taxes longtext NOT NULL,
  subtotal_minor bigint NOT NULL DEFAULT 0,
  tax_minor bigint NOT NULL DEFAULT 0,
  total_minor bigint NOT NULL DEFAULT 0,
  paid_minor bigint NOT NULL DEFAULT 0,
  notes text NULL,
  terms text NULL,
  seller longtext NULL,
  buyer longtext NULL,
  issued_at datetime NULL,
  issued_by bigint(20) unsigned NULL,
  decided_at datetime NULL,
  voided_at datetime NULL,
  voided_by bigint(20) unsigned NULL,
  void_reason varchar(500) NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  archived_at datetime NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY number (number),
  KEY client_id (client_id),
  KEY kind_status (kind,status),
  KEY quote_id (quote_id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}finance_payments (
  id binary(16) NOT NULL,
  document_id binary(16) NOT NULL,
  amount_minor bigint NOT NULL,
  currency char(3) NOT NULL,
  paid_on date NOT NULL,
  method varchar(20) NOT NULL,
  reference varchar(200) NULL,
  note varchar(500) NULL,
  created_by bigint(20) unsigned NULL,
  created_at datetime NOT NULL,
  voided_at datetime NULL,
  voided_by bigint(20) unsigned NULL,
  PRIMARY KEY  (id),
  KEY document_id (document_id)
) {$charsetCollate};",
            "CREATE TABLE {$prefix}counters (
  name varchar(60) NOT NULL,
  value int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (name)
) {$charsetCollate};",
        ];
    }
}
