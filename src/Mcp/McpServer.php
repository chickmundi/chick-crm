<?php

declare(strict_types=1);

namespace ChickCRM\Mcp;

use ChickCRM\Audit\AuditLog;

/**
 * Model Context Protocol over Streamable HTTP (JSON responses, no server-sent events). Handles one
 * JSON-RPC message for the already authenticated user.
 */
final class McpServer
{
    public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26'];

    /**
     * @param mixed $message Decoded JSON-RPC message.
     * @return array<string, mixed>|null The response, or null for a notification.
     */
    public static function handle(mixed $message): ?array
    {
        if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || !is_string($message['method'] ?? null)) {
            return self::error(null, -32600, 'Invalid request.');
        }
        $id = $message['id'] ?? null;
        if (!array_key_exists('id', $message)) {
            return null; // Notifications (initialized, cancelled) need no answer.
        }
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        switch ($message['method']) {
            case 'initialize':
                $asked = is_string($params['protocolVersion'] ?? null) ? $params['protocolVersion'] : '';
                return self::result($id, [
                    'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
                    'capabilities' => ['tools' => ['listChanged' => false]],
                    'serverInfo' => ['name' => 'chick-crm', 'title' => 'Chick CRM', 'version' => defined('CCRM_VERSION') ? (string) constant('CCRM_VERSION') : '1'],
                    'instructions' => 'Chick CRM is the internal CRM of Chick Service, a web agency. Use it to research businesses for new website projects: '
                        . 'start_research, then get_research for the instructions, do the web research yourself, then submit_research. '
                        . 'Never invent facts, social profiles or statistics; cite the page for every fact. ' . Tools::UNTRUSTED_NOTE,
                ]);
            case 'ping':
                return self::result($id, []);
            case 'tools/list':
                return self::result($id, ['tools' => Tools::definitions()]);
            case 'tools/call':
                $name = is_string($params['name'] ?? null) ? $params['name'] : '';
                $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
                [$isError, $data] = Tools::call($name, $args);
                if (!$isError && in_array($name, ['start_research', 'submit_research'], true)) {
                    AuditLog::record('mcp_' . $name, 'ccrm_research_runs', null, null, ['user_id' => get_current_user_id()]);
                }
                $text = is_string($data) ? $data : (string) wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
                $result = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => $isError];
                if (!$isError && is_array($data) && !array_is_list($data)) {
                    $result['structuredContent'] = $data;
                }
                return self::result($id, $result);
            case 'resources/list':
                return self::result($id, ['resources' => []]);
            case 'prompts/list':
                return self::result($id, ['prompts' => []]);
            default:
                return self::error($id, -32601, 'Method not found.');
        }
    }

    /**
     * @param array<mixed> $result
     * @return array<string, mixed>
     */
    private static function result(mixed $id, array $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result === [] ? new \stdClass() : $result];
    }

    /** @return array<string, mixed> */
    public static function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
