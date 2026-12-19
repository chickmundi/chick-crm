<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

use ChickCRM\Core\Uuid;

/**
 * Read access to project types and their workflow templates.
 */
final class ProjectTypeRepository
{
    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results(
            "SELECT * FROM {$wpdb->prefix}ccrm_project_types WHERE archived_at IS NULL ORDER BY position ASC",
            ARRAY_A
        ) ?: [];

        return array_values(array_map([self::class, 'hydrate'], $rows));
    }

    /** @return array<string, mixed>|null */
    public function find(string $id): ?array
    {
        global $wpdb;
        if (!Uuid::isValid($id)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ccrm_project_types WHERE id = %s AND archived_at IS NULL",
            Uuid::toBytes($id)
        ), ARRAY_A);

        return is_array($row) ? self::hydrate($row) : null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrate(array $row): array
    {
        $template = json_decode((string) $row['template'], true);

        return [
            'id' => Uuid::toString((string) $row['id']),
            'key' => (string) $row['type_key'],
            'name' => (string) $row['name'],
            'description' => $row['description'] !== null ? (string) $row['description'] : null,
            'template' => is_array($template) ? $template : ['stages' => [], 'tasks' => []],
        ];
    }
}
