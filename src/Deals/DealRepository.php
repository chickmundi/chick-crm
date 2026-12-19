<?php

declare(strict_types=1);

namespace ChickCRM\Deals;

use ChickCRM\Core\Money;
use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class DealRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_deals';
    }

    protected function columns(): array
    {
        return [
            'client_id', 'primary_contact_id', 'pipeline_id', 'stage_id', 'title', 'value_minor', 'currency',
            'probability', 'expected_close', 'owner_id', 'lost_reason', 'notes', 'position', 'closed_at',
            'created_by', 'created_at', 'updated_at', 'archived_at',
        ];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'primary_contact_id', 'pipeline_id', 'stage_id'];
    }

    protected function intColumns(): array
    {
        return ['created_by', 'owner_id', 'probability', 'position', 'value_minor'];
    }

    public function hydrate(array $row): array
    {
        $row = parent::hydrate($row);
        $row['value'] = $row['value_minor'] !== null
            ? Money::ofMinor((int) $row['value_minor'], (string) $row['currency'])->toArray()
            : null;
        if (array_key_exists('client_name', $row)) {
            $row['client_name'] = $row['client_name'] !== null ? (string) $row['client_name'] : null;
        }

        return $row;
    }

    /**
     * Active deals, with the client's name, for the board or a client page.
     *
     * @return list<array<string, mixed>>
     */
    public function list(?string $pipelineId, ?string $clientId, string $query, int $limit): array
    {
        global $wpdb;
        $clients = $wpdb->prefix . 'ccrm_clients';
        $where = ['d.archived_at IS NULL'];
        $args = [];
        if ($pipelineId !== null) {
            $where[] = 'd.pipeline_id = %s';
            $args[] = Uuid::toBytes($pipelineId);
        }
        if ($clientId !== null) {
            $where[] = 'd.client_id = %s';
            $args[] = Uuid::toBytes($clientId);
        }
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(d.title LIKE %s OR c.display_name LIKE %s)';
            array_push($args, $like, $like);
        }
        $args[] = $limit;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.*, c.display_name AS client_name FROM {$this->table()} d
             LEFT JOIN {$clients} c ON c.id = d.client_id
             WHERE " . implode(' AND ', $where) . ' ORDER BY d.position ASC, d.created_at DESC LIMIT %d',
            ...$args
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }

    /** @return list<string> */
    public function idsForClient(string $clientId): array
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE client_id = %s",
            Uuid::toBytes($clientId)
        ));

        return array_values(array_map(static fn ($b): string => Uuid::toString((string) $b), $ids ?: []));
    }

    /** @return list<array{key: string, kind: string}> Stage key and kind of the client's active deals. */
    public function stageKindsForClient(string $clientId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.stage_key, s.kind FROM {$this->table()} d
             INNER JOIN {$wpdb->prefix}ccrm_stages s ON s.id = d.stage_id
             WHERE d.client_id = %s AND d.archived_at IS NULL",
            Uuid::toBytes($clientId)
        ), ARRAY_A) ?: [];

        return array_values(array_map(
            static fn (array $r): array => ['key' => (string) $r['stage_key'], 'kind' => (string) $r['kind']],
            $rows
        ));
    }

    public function nextPosition(string $stageId): int
    {
        global $wpdb;
        $max = $wpdb->get_var($wpdb->prepare(
            "SELECT MAX(position) FROM {$this->table()} WHERE stage_id = %s AND archived_at IS NULL",
            Uuid::toBytes($stageId)
        ));

        return $max === null ? 0 : (int) $max + 1;
    }

    /**
     * Places a deal at $position in its stage and shifts the others to keep the order dense.
     */
    public function reorder(string $dealId, string $stageId, int $position): void
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$this->table()} WHERE stage_id = %s AND archived_at IS NULL AND id <> %s
             ORDER BY position ASC, created_at ASC",
            Uuid::toBytes($stageId),
            Uuid::toBytes($dealId)
        )) ?: [];
        $ids = array_values(array_map('strval', $ids));
        $position = max(0, min($position, count($ids)));
        array_splice($ids, $position, 0, [Uuid::toBytes($dealId)]);
        foreach ($ids as $index => $id) {
            $wpdb->update($this->table(), ['position' => $index], ['id' => $id]);
        }
    }

    /** @return list<array<string, mixed>> Open deals expected to close on or before $date. */
    public function closingBy(string $date, int $limit): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT d.*, c.display_name AS client_name FROM {$this->table()} d
             INNER JOIN {$wpdb->prefix}ccrm_stages s ON s.id = d.stage_id AND s.kind = 'open'
             LEFT JOIN {$wpdb->prefix}ccrm_clients c ON c.id = d.client_id
             WHERE d.archived_at IS NULL AND d.expected_close IS NOT NULL AND d.expected_close <= %s
             ORDER BY d.expected_close ASC LIMIT %d",
            $date,
            $limit
        ), ARRAY_A);

        return $this->hydrateAll($rows);
    }
}
