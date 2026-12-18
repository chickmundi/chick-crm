<?php

declare(strict_types=1);

namespace ChickCRM\Core;

/**
 * Shared table access for records keyed by a BINARY(16) UUID. All SQL goes through $wpdb->prepare.
 * Subclasses name the table, the writable columns and how to type a row for the API.
 */
abstract class Repository
{
    /** Table name without the WordPress prefix, e.g. "ccrm_deals". */
    abstract protected function tableName(): string;

    /** @return list<string> Columns that insert/update may write. */
    abstract protected function columns(): array;

    /** @return list<string> UUID columns other than id, converted to and from text. */
    protected function uuidColumns(): array
    {
        return [];
    }

    /** @return list<string> */
    protected function intColumns(): array
    {
        return ['created_by'];
    }

    /** @return list<string> */
    protected function boolColumns(): array
    {
        return [];
    }

    public function table(): string
    {
        global $wpdb;

        return $wpdb->prefix . $this->tableName();
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        global $wpdb;
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$this->table()} WHERE id = %s", Uuid::toBytes($id)),
            ARRAY_A
        );

        return is_array($row) ? $this->hydrate($row) : null;
    }

    public function existsActive(string $id): bool
    {
        $row = $this->find($id);

        return $row !== null && ($row['archived_at'] ?? null) === null;
    }

    /** @param array<string, string|int|null> $data */
    public function insert(string $id, array $data): void
    {
        global $wpdb;
        $row = $this->toDb($data);
        $row['id'] = Uuid::toBytes($id);
        $wpdb->insert($this->table(), $row);
    }

    /** @param array<string, string|int|null> $data */
    public function update(string $id, array $data): void
    {
        global $wpdb;
        $row = $this->toDb($data);
        if ($row === []) {
            return;
        }
        $wpdb->update($this->table(), $row, ['id' => Uuid::toBytes($id)]);
    }

    /**
     * @param array<string, string|int|null> $data
     * @return array<string, string|int|null>
     */
    private function toDb(array $data): array
    {
        $row = array_intersect_key($data, array_flip($this->columns()));
        foreach ($this->uuidColumns() as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = Uuid::toBytes($row[$column]);
            }
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function hydrate(array $row): array
    {
        $row['id'] = Uuid::toString((string) $row['id']);
        foreach ($this->uuidColumns() as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] !== null ? Uuid::toString((string) $row[$column]) : null;
            }
        }
        foreach ($this->intColumns() as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] !== null ? (int) $row[$column] : null;
            }
        }
        foreach ($this->boolColumns() as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = (bool) $row[$column];
            }
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>>|null $rows
     * @return list<array<string, mixed>>
     */
    protected function hydrateAll(?array $rows): array
    {
        return array_values(array_map(fn (array $row): array => $this->hydrate($row), $rows ?? []));
    }
}
