<?php

declare(strict_types=1);

namespace ChickCRM\Audit;

use ChickCRM\Core\Uuid;

/**
 * Append-only record of every change. Nothing in the plugin updates or deletes audit rows.
 */
final class AuditLog
{
    /**
     * @param array<string, mixed>|null $before
     * @param array<string, mixed>|null $after
     */
    public static function record(
        string $action,
        string $table,
        ?string $recordId,
        ?array $before = null,
        ?array $after = null
    ): void {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'ccrm_audit_log',
            [
                'id' => Uuid::v7Bytes(),
                'actor_id' => get_current_user_id() ?: null,
                'action' => $action,
                'table_name' => $table,
                'record_id' => $recordId !== null ? Uuid::toBytes($recordId) : null,
                'before_data' => $before !== null ? wp_json_encode($before) : null,
                'after_data' => $after !== null ? wp_json_encode($after) : null,
                'ip' => self::clientIp(),
                'created_at' => current_time('mysql', true),
            ],
            ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );
    }

    private static function clientIp(): ?string
    {
        // REMOTE_ADDR only: forwarded headers can be spoofed on shared hosting.
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }
}
