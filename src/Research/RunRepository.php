<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Core\Repository;
use ChickCRM\Core\Uuid;

final class RunRepository extends Repository
{
    public const STEPS = ['identify', 'website', 'crawl', 'extract', 'social', 'audit', 'competitors', 'report', 'review'];

    protected function tableName(): string
    {
        return 'ccrm_research_runs';
    }

    protected function columns(): array
    {
        return ['client_id', 'project_id', 'query_name', 'query_location', 'website_url', 'status', 'mode',
            'chosen_candidate_id', 'created_by', 'created_at', 'updated_at', 'completed_at', 'archived_at'];
    }

    protected function uuidColumns(): array
    {
        return ['client_id', 'project_id', 'chosen_candidate_id'];
    }

    /** @return list<array<string, mixed>> Runs with client name and fact counts, newest first. */
    public function list(?string $clientId, int $limit = 200): array
    {
        global $wpdb;
        $runs = $this->table();
        $clients = $wpdb->prefix . 'ccrm_clients';
        $facts = $wpdb->prefix . 'ccrm_facts';
        $where = 'r.archived_at IS NULL';
        $args = [];
        if ($clientId !== null) {
            $where .= ' AND r.client_id = %s';
            $args[] = Uuid::toBytes($clientId);
        }
        $args[] = $limit;
        $sql = "SELECT r.*, c.display_name AS client_name,
              (SELECT COUNT(*) FROM {$facts} f WHERE f.run_id = r.id AND f.status IN ('unverified','ai_assumption') AND f.superseded_by IS NULL) AS facts_to_review,
              (SELECT COUNT(*) FROM {$facts} f WHERE f.run_id = r.id AND f.status = 'verified') AS facts_verified
            FROM {$runs} r LEFT JOIN {$clients} c ON c.id = r.client_id
            WHERE {$where} ORDER BY r.created_at DESC LIMIT %d";

        return array_map(static function (array $row): array {
            $row['facts_to_review'] = (int) $row['facts_to_review'];
            $row['facts_verified'] = (int) $row['facts_verified'];
            return $row;
        }, $this->hydrateAll($wpdb->get_results($wpdb->prepare($sql, ...$args), ARRAY_A)));
    }

    /** @return list<array<string, mixed>> */
    public function steps(string $runId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT step_key, status, attempts, message, started_at, finished_at FROM {$wpdb->prefix}ccrm_research_steps WHERE run_id = %s",
            Uuid::toBytes($runId)
        ), ARRAY_A) ?: [];
        $byKey = array_column($rows, null, 'step_key');
        $out = [];
        foreach (self::STEPS as $key) {
            $row = $byKey[$key] ?? ['step_key' => $key, 'status' => 'pending', 'attempts' => 0, 'message' => null, 'started_at' => null, 'finished_at' => null];
            $row['attempts'] = (int) $row['attempts'];
            $out[] = $row;
        }

        return $out;
    }

    public function setStep(string $runId, string $step, string $status, ?string $message = null): void
    {
        global $wpdb;
        $now = current_time('mysql', true);
        $table = $wpdb->prefix . 'ccrm_research_steps';
        $finished = in_array($status, ['done', 'failed', 'skipped'], true) ? $now : null;
        $started = $status === 'running' ? $now : null;
        $wpdb->query($wpdb->prepare(
            "INSERT INTO {$table} (id, run_id, step_key, status, attempts, message, started_at, finished_at, updated_at)
             VALUES (%s, %s, %s, %s, %d, NULLIF(%s, ''), NULLIF(%s, ''), NULLIF(%s, ''), %s)
             ON DUPLICATE KEY UPDATE status = VALUES(status), message = VALUES(message),
               attempts = attempts + VALUES(attempts), started_at = COALESCE(VALUES(started_at), started_at),
               finished_at = VALUES(finished_at), updated_at = VALUES(updated_at)",
            Uuid::v7Bytes(), Uuid::toBytes($runId), $step, $status, $status === 'running' ? 1 : 0,
            $message !== null ? mb_substr($message, 0, 500) : null, $started, $finished, $now
        ));
    }
}
