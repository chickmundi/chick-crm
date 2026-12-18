<?php

declare(strict_types=1);

namespace ChickCRM\Clients;

use ChickCRM\Core\Uuid;

/**
 * Database access for clients. All SQL goes through $wpdb->prepare.
 */
final class ClientRepository
{
    private const COLUMNS = [
        'display_name', 'legal_name', 'industry', 'website_url', 'email', 'phone', 'address_line',
        'city', 'region', 'country', 'preferred_language', 'default_currency', 'lifecycle_stage',
        'lifecycle_override', 'lead_source', 'account_manager_id', 'lost_reason', 'description',
        'created_by', 'created_at', 'updated_at', 'archived_at',
    ];

    private function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'ccrm_clients';
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %s", Uuid::toBytes($id)),
            ARRAY_A
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(string $query, ?string $stage, bool $includeArchived, int $page, int $perPage): array
    {
        global $wpdb;

        $where = ['1=1'];
        $args = [];
        if (!$includeArchived) {
            $where[] = 'archived_at IS NULL';
        }
        if ($stage !== null) {
            $where[] = 'lifecycle_stage = %s';
            $args[] = $stage;
        }
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(display_name LIKE %s OR legal_name LIKE %s OR email LIKE %s OR website_url LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }
        $whereSql = implode(' AND ', $where);

        $countSql = "SELECT COUNT(*) FROM {$this->table()} WHERE {$whereSql}";
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare($countSql, ...$args) : $countSql);

        $listSql = "SELECT * FROM {$this->table()} WHERE {$whereSql} ORDER BY display_name ASC LIMIT %d OFFSET %d";
        $rows = $wpdb->get_results(
            $wpdb->prepare($listSql, ...array_merge($args, [$perPage, ($page - 1) * $perPage])),
            ARRAY_A
        );

        return [
            'items' => array_map(fn (array $row): array => $this->hydrate($row), $rows ?: []),
            'total' => $total,
        ];
    }

    /** @param array<string, string|int|null> $data */
    public function insert(string $id, array $data): void
    {
        global $wpdb;

        $row = array_intersect_key($data, array_flip(self::COLUMNS));
        $row['id'] = Uuid::toBytes($id);
        $wpdb->insert($this->table(), $row);
    }

    /** @param array<string, string|int|null> $data */
    public function update(string $id, array $data): void
    {
        global $wpdb;

        $row = array_intersect_key($data, array_flip(self::COLUMNS));
        if ($row === []) {
            return;
        }
        $wpdb->update($this->table(), $row, ['id' => Uuid::toBytes($id)]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function hydrate(array $row): array
    {
        $row['id'] = Uuid::toString((string) $row['id']);
        foreach (['account_manager_id', 'created_by'] as $intField) {
            $row[$intField] = $row[$intField] !== null ? (int) $row[$intField] : null;
        }
        $row['lifecycle_override'] = (bool) $row['lifecycle_override'];

        return $row;
    }
}
