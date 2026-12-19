<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class CompetitorRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_competitors';
    }

    protected function columns(): array
    {
        return ['run_id', 'client_id', 'name', 'website_url', 'reason', 'source_url', 'status', 'created_by', 'created_at', 'updated_at'];
    }

    protected function uuidColumns(): array
    {
        return ['run_id', 'client_id'];
    }

    /** @return list<array<string, mixed>> */
    public function forClient(string $clientId): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE client_id = %s ORDER BY FIELD(status,'accepted','suggested','removed'), created_at ASC",
            Uuid::toBytes($clientId)
        ), ARRAY_A));
    }

    public function existsByName(string $clientId, string $name): bool
    {
        global $wpdb;

        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$this->table()} WHERE client_id = %s AND LOWER(name) = LOWER(%s)",
            Uuid::toBytes($clientId), $name
        )) > 0;
    }
}
