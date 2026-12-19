<?php

declare(strict_types=1);

namespace ChickCRM\Prompts;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class PromptRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_build_prompts';
    }

    protected function columns(): array
    {
        return ['client_id', 'project_id', 'version', 'title', 'status', 'sections', 'created_by', 'created_at', 'updated_at', 'finalized_at', 'finalized_by', 'archived_at'];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'project_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'finalized_by', 'version'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        if (array_key_exists('sections', $row)) {
            $decoded = is_string($row['sections']) ? json_decode($row['sections'], true) : null;
            $row['sections'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }

    /** @return list<array<string, mixed>> Without section bodies, newest first; all clients when $clientId is null. */
    public function listing(?string $clientId): array
    {
        global $wpdb;
        $clients = $wpdb->prefix . 'ccrm_clients';
        $where = 'p.archived_at IS NULL';
        $args = [];
        if ($clientId !== null) {
            $where .= ' AND p.client_id = %s';
            $args[] = Uuid::toBytes($clientId);
        }
        $sql = "SELECT p.id, p.client_id, p.project_id, p.version, p.title, p.status, p.created_at, p.updated_at, p.finalized_at, c.display_name AS client_name
            FROM {$this->table()} p LEFT JOIN {$clients} c ON c.id = p.client_id WHERE {$where} ORDER BY p.updated_at DESC LIMIT 200";

        return $this->hydrateAll($wpdb->get_results($args === [] ? $sql : $wpdb->prepare($sql, ...$args), ARRAY_A));
    }

    public function nextVersion(string $clientId): int
    {
        global $wpdb;

        return 1 + (int) $wpdb->get_var($wpdb->prepare("SELECT MAX(version) FROM {$this->table()} WHERE client_id = %s", Uuid::toBytes($clientId)));
    }

    /** @return array<string, mixed>|null Newest version for a client, final first. */
    public function latestFor(string $clientId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE client_id = %s AND archived_at IS NULL ORDER BY (status = 'final') DESC, version DESC LIMIT 1",
            Uuid::toBytes($clientId)
        ), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }
}
