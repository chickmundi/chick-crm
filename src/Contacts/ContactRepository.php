<?php

declare(strict_types=1);

namespace ChickCRM\Contacts;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class ContactRepository extends Repository
{
    protected function tableName(): string
    {
        return 'ccrm_contacts';
    }

    protected function columns(): array
    {
        return [
            'first_name', 'last_name', 'email', 'phone', 'whatsapp', 'job_title', 'preferred_language',
            'consent_email', 'consent_source', 'consent_at', 'notes', 'created_by', 'created_at',
            'updated_at', 'archived_at',
        ];
    }

    protected function boolColumns(): array
    {
        return ['consent_email'];
    }

    private function linkTable(): string
    {
        global $wpdb;

        return $wpdb->prefix . 'ccrm_client_contacts';
    }

    /**
     * @return array{items: list<array<string, mixed>>, total: int}
     */
    public function search(string $query, ?string $clientId, int $page, int $perPage): array
    {
        global $wpdb;
        $join = '';
        $select = 'c.*';
        $where = ['c.archived_at IS NULL'];
        $args = [];
        if ($clientId !== null) {
            $join = "INNER JOIN {$this->linkTable()} l ON l.contact_id = c.id AND l.client_id = %s";
            $select = 'c.*, l.role AS link_role, l.is_primary AS link_is_primary';
            $args[] = Uuid::toBytes($clientId);
        }
        if ($query !== '') {
            $like = '%' . $wpdb->esc_like($query) . '%';
            $where[] = '(c.first_name LIKE %s OR c.last_name LIKE %s OR c.email LIKE %s OR c.phone LIKE %s)';
            array_push($args, $like, $like, $like, $like);
        }
        $whereSql = implode(' AND ', $where);
        $from = "FROM {$this->table()} c {$join} WHERE {$whereSql}";
        $total = (int) $wpdb->get_var($args ? $wpdb->prepare("SELECT COUNT(*) {$from}", ...$args) : "SELECT COUNT(*) {$from}");
        $order = $clientId !== null ? 'l.is_primary DESC, c.first_name ASC' : 'c.first_name ASC, c.last_name ASC';
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT {$select} {$from} ORDER BY {$order} LIMIT %d OFFSET %d",
                ...array_merge($args, [$perPage, ($page - 1) * $perPage])
            ),
            ARRAY_A
        );

        return ['items' => array_map([$this, 'withLink'], $this->hydrateAll($rows)), 'total' => $total];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function withLink(array $row): array
    {
        if (array_key_exists('link_role', $row)) {
            $row['link'] = ['role' => $row['link_role'], 'is_primary' => (bool) $row['link_is_primary']];
            unset($row['link_role'], $row['link_is_primary']);
        }

        return $row;
    }

    /** @return array{role: string|null, is_primary: bool}|null */
    public function findLink(string $clientId, string $contactId): ?array
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT role, is_primary FROM {$this->linkTable()} WHERE client_id = %s AND contact_id = %s",
            Uuid::toBytes($clientId),
            Uuid::toBytes($contactId)
        ), ARRAY_A);

        return is_array($row)
            ? ['role' => $row['role'] !== null ? (string) $row['role'] : null, 'is_primary' => (bool) $row['is_primary']]
            : null;
    }

    /** @param array{role?: string|null, is_primary?: int} $link */
    public function saveLink(string $clientId, string $contactId, array $link): void
    {
        global $wpdb;
        $client = Uuid::toBytes($clientId);
        if (($link['is_primary'] ?? 0) === 1) {
            // Only one primary contact per client.
            $wpdb->update($this->linkTable(), ['is_primary' => 0], ['client_id' => $client]);
        }
        $existing = $this->findLink($clientId, $contactId);
        if ($existing === null) {
            $wpdb->insert($this->linkTable(), [
                'client_id' => $client,
                'contact_id' => Uuid::toBytes($contactId),
                'role' => $link['role'] ?? null,
                'is_primary' => $link['is_primary'] ?? 0,
            ]);
            return;
        }
        if ($link !== []) {
            $wpdb->update(
                $this->linkTable(),
                $link,
                ['client_id' => $client, 'contact_id' => Uuid::toBytes($contactId)]
            );
        }
    }

    public function deleteLink(string $clientId, string $contactId): void
    {
        global $wpdb;
        $wpdb->delete($this->linkTable(), [
            'client_id' => Uuid::toBytes($clientId),
            'contact_id' => Uuid::toBytes($contactId),
        ]);
    }

    /** @return list<string> Client ids this contact is linked to. */
    public function clientIdsFor(string $contactId): array
    {
        global $wpdb;
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT client_id FROM {$this->linkTable()} WHERE contact_id = %s",
            Uuid::toBytes($contactId)
        ));

        return array_values(array_map(static fn ($b): string => Uuid::toString((string) $b), $ids ?: []));
    }
}
