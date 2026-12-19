<?php

declare(strict_types=1);

namespace ChickCRM\Reports;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class ReportRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_research_reports';
    }

    protected function columns(): array
    {
        return ['client_id', 'run_id', 'version', 'language', 'title', 'status', 'sections', 'sources', 'share_hash', 'share_expires_at',
            'created_by', 'created_at', 'updated_at', 'finalized_at', 'finalized_by', 'archived_at'];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'run_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'finalized_by', 'version'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        foreach (['sections', 'sources'] as $json) {
            if (array_key_exists($json, $row)) {
                $decoded = is_string($row[$json]) ? json_decode($row[$json], true) : null;
                $row[$json] = is_array($decoded) ? $decoded : [];
            }
        }

        return $row;
    }

    /** @return list<array<string, mixed>> Versions for a client, newest first, without their bodies. */
    public function forClient(string $clientId): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT id, client_id, run_id, version, language, title, status, share_hash, share_expires_at, created_by, created_at, updated_at, finalized_at, finalized_by, archived_at
             FROM {$this->table()} WHERE client_id = %s AND archived_at IS NULL ORDER BY version DESC LIMIT 100",
            Uuid::toBytes($clientId)
        ), ARRAY_A));
    }

    public function nextVersion(string $clientId): int
    {
        global $wpdb;

        return 1 + (int) $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(version) FROM {$this->table()} WHERE client_id = %s",
            Uuid::toBytes($clientId)
        ));
    }

    /** @return array<string, mixed>|null */
    public function findByShareHash(string $hash): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE share_hash = %s AND archived_at IS NULL LIMIT 1",
            $hash
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }
}
