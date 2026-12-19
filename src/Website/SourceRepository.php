<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

/** Pages the CRM fetched, with their readable text, kept as the source behind facts. */
final class SourceRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_sources';
    }

    protected function columns(): array
    {
        return ['run_id', 'kind', 'url', 'title', 'http_status', 'content_hash', 'content_text', 'fetched_at', 'created_at'];
    }

    protected function uuidColumns(): array
    {
        return ['run_id'];
    }

    protected function intColumns(): array
    {
        return ['http_status'];
    }

    /** @return list<array<string, mixed>> Pages of a run, without their text. */
    public function forRun(string $runId, string $kind = 'web_page'): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT id, run_id, kind, url, title, http_status, content_hash, fetched_at, created_at FROM {$this->table()}
             WHERE run_id = %s AND kind = %s ORDER BY created_at, id",
            Uuid::toBytes($runId),
            $kind
        ), ARRAY_A));
    }

    public function deleteForRun(string $runId, string $kind = 'web_page'): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare("DELETE FROM {$this->table()} WHERE run_id = %s AND kind = %s", Uuid::toBytes($runId), $kind));
    }
}
