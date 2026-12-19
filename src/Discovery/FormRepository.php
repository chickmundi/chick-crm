<?php

declare(strict_types=1);

namespace ChickCRM\Discovery;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class FormRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_discovery_forms';
    }

    protected function columns(): array
    {
        return ['client_id', 'token_hash', 'language', 'questions', 'status', 'expires_at', 'answered_count', 'submitted_at', 'created_by', 'created_at', 'updated_at'];
    }

    protected function uuidColumns(): array
    {
        return ['client_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'answered_count'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        if (array_key_exists('questions', $row)) {
            $decoded = is_string($row['questions']) ? json_decode($row['questions'], true) : null;
            $row['questions'] = is_array($decoded) ? $decoded : [];
        }

        return $row;
    }

    /** @return list<array<string, mixed>> Newest first. */
    public function forClient(string $clientId): array
    {
        global $wpdb;

        return $this->hydrateAll($wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$this->table()} WHERE client_id = %s ORDER BY created_at DESC LIMIT 50",
            Uuid::toBytes($clientId)
        ), ARRAY_A));
    }

    /** @return array<string, mixed>|null */
    public function findByTokenHash(string $hash): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$this->table()} WHERE token_hash = %s LIMIT 1", $hash), ARRAY_A);

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /** Closes the client's other open forms, so only one link works at a time. */
    public function closeOpen(string $clientId, string $exceptId, string $now): void
    {
        global $wpdb;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$this->table()} SET status = 'closed', updated_at = %s WHERE client_id = %s AND status = 'open' AND id <> %s",
            $now, Uuid::toBytes($clientId), Uuid::toBytes($exceptId)
        ));
    }
}
