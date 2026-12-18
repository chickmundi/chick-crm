<?php

declare(strict_types=1);

namespace ChickCRM\Deals;

use ChickCRM\Core\Uuid;

/**
 * Read access to pipelines and their stages (editing them comes with the settings screen).
 */
final class PipelineRepository
{
    /** @return list<array<string, mixed>> Pipelines with their ordered stages. */
    public function all(): array
    {
        global $wpdb;
        $p = $wpdb->prefix . 'ccrm_pipelines';
        $s = $wpdb->prefix . 'ccrm_stages';
        $pipelines = $wpdb->get_results(
            "SELECT * FROM {$p} WHERE archived_at IS NULL ORDER BY is_default DESC, position ASC",
            ARRAY_A
        ) ?: [];
        $stages = $wpdb->get_results(
            "SELECT * FROM {$s} WHERE archived_at IS NULL ORDER BY position ASC",
            ARRAY_A
        ) ?: [];

        $byPipeline = [];
        foreach ($stages as $stage) {
            $byPipeline[(string) $stage['pipeline_id']][] = self::stage($stage);
        }

        return array_values(array_map(static fn (array $row): array => [
            'id' => Uuid::toString((string) $row['id']),
            'name' => (string) $row['name'],
            'is_default' => (bool) $row['is_default'],
            'stages' => $byPipeline[(string) $row['id']] ?? [],
        ], $pipelines));
    }

    /** @return array<string, mixed>|null */
    public function findStage(string $stageId): ?array
    {
        global $wpdb;
        if (!Uuid::isValid($stageId)) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$wpdb->prefix}ccrm_stages WHERE id = %s AND archived_at IS NULL",
            Uuid::toBytes($stageId)
        ), ARRAY_A);

        return is_array($row) ? self::stage($row) : null;
    }

    /** @return array<string, mixed>|null First stage of the default pipeline. */
    public function defaultStage(): ?array
    {
        foreach ($this->all() as $pipeline) {
            return $pipeline['stages'][0] ?? null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function stage(array $row): array
    {
        return [
            'id' => Uuid::toString((string) $row['id']),
            'pipeline_id' => Uuid::toString((string) $row['pipeline_id']),
            'key' => (string) $row['stage_key'],
            'name' => (string) $row['name'],
            'kind' => (string) $row['kind'],
            'probability' => (int) $row['probability'],
            'position' => (int) $row['position'],
        ];
    }
}
