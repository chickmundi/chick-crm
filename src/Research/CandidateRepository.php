<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class CandidateRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_business_candidates';
    }

    protected function columns(): array
    {
        return ['run_id', 'name', 'address', 'phone', 'website_url', 'maps_url', 'place_id', 'source_url', 'note', 'created_at'];
    }

    protected function uuidColumns(): array
    {
        return ['run_id'];
    }

    /** @return list<array<string, mixed>> */
    public function forRun(string $runId): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE run_id = %s ORDER BY created_at ASC, id ASC",
            Uuid::toBytes($runId)
        ), ARRAY_A));
    }

    public function deleteForRun(string $runId): void
    {
        global $wpdb;
        $wpdb->delete($this->table(), ['run_id' => Uuid::toBytes($runId)]);
    }
}
