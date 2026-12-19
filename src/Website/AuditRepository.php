<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

/** Website check results: kind "checks" (the CRM's own) or "mobile"/"desktop" (PageSpeed). */
final class AuditRepository extends Repository
{
    public const KINDS = ['checks', 'mobile', 'desktop'];

    protected function tableName(): string
    {
        return 'ccrm_website_audits';
    }

    protected function columns(): array
    {
        return ['run_id', 'client_id', 'url', 'kind', 'performance', 'accessibility', 'seo', 'best_practices', 'metrics', 'findings', 'screenshot', 'created_at'];
    }

    protected function uuidColumns(): array
    {
        return ['run_id', 'client_id'];
    }

    protected function intColumns(): array
    {
        return ['performance', 'accessibility', 'seo', 'best_practices'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        foreach (['metrics', 'findings'] as $json) {
            if (array_key_exists($json, $row)) {
                $row[$json] = is_string($row[$json]) ? json_decode($row[$json], true) : null;
            }
        }

        return $row;
    }

    /** @return array<string, mixed>|null Newest audit of this kind for the run. */
    public function latest(string $runId, string $kind): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE run_id = %s AND kind = %s ORDER BY created_at DESC, id DESC LIMIT 1",
            Uuid::toBytes($runId),
            $kind
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** @return array<string, mixed>|null Newest audit of this kind for any of the client's runs. */
    public function latestForClient(string $clientId, string $kind): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE client_id = %s AND kind = %s ORDER BY created_at DESC, id DESC LIMIT 1",
            Uuid::toBytes($clientId),
            $kind
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }
}
