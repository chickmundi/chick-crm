<?php

declare(strict_types=1);

namespace ChickCRM\Mcp;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\Uuid;

/**
 * A small OAuth 2.1 authorization server so Claude (claude.ai, Desktop, mobile, Claude Code) can
 * connect to the CRM as the signed-in user: dynamic client registration limited to Claude's
 * callback and loopback addresses, authorization code with S256 PKCE, and rotating refresh tokens.
 * Sign-in goes through the normal WordPress login, two-step login included. Only token hashes are
 * stored, and a user can revoke a connection at any time.
 */
final class OAuth
{
    public const SCOPE = 'crm';
    private const ACCESS_TTL = 3600;
    private const REFRESH_TTL = 30 * DAY_IN_SECONDS;
    private const CODE_TTL = 600;
    private const CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    public static function issuer(): string
    {
        return untrailingslashit(home_url());
    }

    public static function resource(): string
    {
        return self::issuer() . '/mcp';
    }

    /** @return array<string, mixed> RFC 9728 protected resource metadata. */
    public static function resourceMetadata(): array
    {
        return [
            'resource' => self::resource(),
            'authorization_servers' => [self::issuer()],
            'scopes_supported' => [self::SCOPE],
            'bearer_methods_supported' => ['header'],
            'resource_name' => 'Chick CRM',
        ];
    }

    /** @return array<string, mixed> RFC 8414 authorization server metadata. */
    public static function serverMetadata(): array
    {
        $base = self::issuer();

        return [
            'issuer' => $base,
            'authorization_endpoint' => $base . '/oauth/authorize',
            'token_endpoint' => $base . '/oauth/token',
            'registration_endpoint' => $base . '/oauth/register',
            'revocation_endpoint' => $base . '/oauth/revoke',
            'scopes_supported' => [self::SCOPE],
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ];
    }

    /** Claude's hosted callback, or a loopback /callback on any port (Claude Code). */
    public static function redirectAllowed(string $uri): bool
    {
        if ($uri === self::CLAUDE_CALLBACK) {
            return true;
        }

        return preg_match('#^http://(localhost|127\.0\.0\.1)(:\d{1,5})?/callback$#', $uri) === 1;
    }

    /** Whether a redirect URI matches one the client registered (loopback ports are ignored). */
    /** @param list<string> $registered */
    public static function redirectMatches(string $given, array $registered): bool
    {
        if (!self::redirectAllowed($given)) {
            return false;
        }
        $strip = static fn (string $u): string => (string) preg_replace('#^(http://(?:localhost|127\.0\.0\.1)):\d{1,5}/#', '$1/', $u);
        foreach ($registered as $r) {
            if (is_string($r) && $strip($r) === $strip($given)) {
                return true;
            }
        }

        return false;
    }

    public static function pkceMatches(string $verifier, string $challenge): bool
    {
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1) {
            return false;
        }
        $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return hash_equals($challenge, $computed);
    }

    /**
     * RFC 7591 registration.
     *
     * @param array<string, mixed> $body
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function register(array $body): array
    {
        if (self::tooMany('register', 20, HOUR_IN_SECONDS)) {
            return [429, ['error' => 'temporarily_unavailable', 'error_description' => 'Too many registrations. Try again later.']];
        }
        $uris = is_array($body['redirect_uris'] ?? null) ? array_values(array_filter($body['redirect_uris'], 'is_string')) : [];
        if ($uris === [] || count($uris) > 5 || array_filter($uris, static fn (string $u): bool => !self::redirectAllowed($u)) !== []) {
            return [400, ['error' => 'invalid_redirect_uri', 'error_description' => 'Only Claude\'s own callback addresses are accepted.']];
        }
        $name = is_string($body['client_name'] ?? null) ? mb_substr(sanitize_text_field($body['client_name']), 0, 200) : 'Claude';
        $clientId = 'ccrm_' . bin2hex(random_bytes(16));
        $now = current_time('mysql', true);
        global $wpdb;
        $wpdb->insert($wpdb->prefix . 'ccrm_oauth_clients', [
            'id' => Uuid::v7Bytes(),
            'client_id' => $clientId,
            'client_name' => $name !== '' ? $name : 'Claude',
            'redirect_uris' => (string) wp_json_encode($uris),
            'created_at' => $now,
        ]);

        return [201, [
            'client_id' => $clientId,
            'client_id_issued_at' => time(),
            'client_name' => $name,
            'redirect_uris' => $uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]];
    }

    /** @return array{client_id: string, client_name: string, redirect_uris: list<string>}|null */
    public function client(string $clientId): ?array
    {
        global $wpdb;
        if (preg_match('/^ccrm_[a-f0-9]{32}$/', $clientId) !== 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare("SELECT client_id, client_name, redirect_uris FROM {$wpdb->prefix}ccrm_oauth_clients WHERE client_id = %s", $clientId), ARRAY_A);
        if (!is_array($row)) {
            return null;
        }
        $uris = json_decode((string) $row['redirect_uris'], true);

        return ['client_id' => (string) $row['client_id'], 'client_name' => (string) $row['client_name'], 'redirect_uris' => is_array($uris) ? array_values(array_filter($uris, 'is_string')) : []];
    }

    /**
     * Checks an authorization request. Returns the error to show (never redirected to an
     * unchecked address), or the validated request.
     *
     * @param array<string, mixed> $q
     * @return string|array{client: array{client_id: string, client_name: string, redirect_uris: list<string>}, redirect_uri: string, state: string, challenge: string}
     */
    public function checkAuthorizeRequest(array $q): string|array
    {
        $client = $this->client(is_string($q['client_id'] ?? null) ? $q['client_id'] : '');
        if ($client === null) {
            return 'This app is not registered with the CRM. Remove the connector in Claude and add it again.';
        }
        $redirect = is_string($q['redirect_uri'] ?? null) ? $q['redirect_uri'] : '';
        if (!self::redirectMatches($redirect, $client['redirect_uris'])) {
            return 'The return address does not match the registered app.';
        }
        if (($q['response_type'] ?? '') !== 'code' || ($q['code_challenge_method'] ?? '') !== 'S256'
            || !is_string($q['code_challenge'] ?? null) || preg_match('/^[A-Za-z0-9_-]{43}$/', $q['code_challenge']) !== 1) {
            return 'The sign-in request is incomplete (PKCE S256 is required).';
        }
        $resource = $q['resource'] ?? null;
        if (is_string($resource) && $resource !== '' && untrailingslashit($resource) !== self::resource()) {
            return 'The sign-in request is for another server.';
        }

        return ['client' => $client, 'redirect_uri' => $redirect, 'state' => is_string($q['state'] ?? null) ? mb_substr($q['state'], 0, 500) : '', 'challenge' => $q['code_challenge']];
    }

    public static function userMayConnect(int $userId): bool
    {
        return user_can($userId, Capabilities::ACCESS) && user_can($userId, Capabilities::CLIENTS_READ);
    }

    public function issueCode(int $userId, string $clientId, string $redirectUri, string $challenge): string
    {
        $code = bin2hex(random_bytes(32));
        set_transient('ccrm_oauth_code_' . hash('sha256', $code), [
            'user_id' => $userId, 'client_id' => $clientId, 'redirect_uri' => $redirectUri, 'challenge' => $challenge,
        ], self::CODE_TTL);
        AuditLog::record('oauth_authorized', 'ccrm_oauth_clients', null, null, ['user_id' => $userId, 'client_id' => $clientId]);

        return $code;
    }

    /**
     * Token endpoint (form-encoded body).
     *
     * @param array<string, mixed> $p
     * @return array{0: int, 1: array<string, mixed>}
     */
    public function token(array $p): array
    {
        if (self::tooMany('token', 60, 15 * MINUTE_IN_SECONDS)) {
            return [429, ['error' => 'slow_down']];
        }
        $grant = is_string($p['grant_type'] ?? null) ? $p['grant_type'] : '';
        $clientId = is_string($p['client_id'] ?? null) ? $p['client_id'] : '';
        if ($grant === 'authorization_code') {
            $code = is_string($p['code'] ?? null) ? $p['code'] : '';
            $key = 'ccrm_oauth_code_' . hash('sha256', $code);
            $data = get_transient($key);
            delete_transient($key); // Single use, even when the rest fails.
            if (!is_array($data) || $code === '' || $data['client_id'] !== $clientId
                || ($p['redirect_uri'] ?? '') !== $data['redirect_uri']
                || !self::pkceMatches(is_string($p['code_verifier'] ?? null) ? $p['code_verifier'] : '', (string) $data['challenge'])) {
                return [400, ['error' => 'invalid_grant']];
            }
            if (!self::userMayConnect((int) $data['user_id'])) {
                return [400, ['error' => 'invalid_grant']];
            }

            return [200, $this->issueTokens((int) $data['user_id'], $clientId, null)];
        }
        if ($grant === 'refresh_token') {
            $refresh = is_string($p['refresh_token'] ?? null) ? $p['refresh_token'] : '';
            global $wpdb;
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT id, client_id, user_id, refresh_expires_at, revoked_at FROM {$wpdb->prefix}ccrm_oauth_tokens WHERE refresh_hash = %s",
                hash('sha256', $refresh)
            ), ARRAY_A);
            if (!is_array($row) || $refresh === '' || $row['revoked_at'] !== null || $row['client_id'] !== $clientId
                || strtotime((string) $row['refresh_expires_at'] . ' UTC') < time() || !self::userMayConnect((int) $row['user_id'])) {
                return [400, ['error' => 'invalid_grant']];
            }

            return [200, $this->issueTokens((int) $row['user_id'], $clientId, (string) $row['id'])];
        }

        return [400, ['error' => 'unsupported_grant_type']];
    }

    /** Revokes the connection a token belongs to (RFC 7009: always answers 200). */
    public function revokeByToken(string $token): void
    {
        global $wpdb;
        $hash = hash('sha256', $token);
        $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}ccrm_oauth_tokens SET revoked_at = %s WHERE (access_hash = %s OR refresh_hash = %s) AND revoked_at IS NULL",
            current_time('mysql', true), $hash, $hash
        ));
    }

    /** The user id an access token belongs to, or null. */
    public function userForAccessToken(string $token): ?int
    {
        global $wpdb;
        if (!str_starts_with($token, 'ccrm_at_')) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT id, user_id, access_expires_at, revoked_at, last_used_at FROM {$wpdb->prefix}ccrm_oauth_tokens WHERE access_hash = %s",
            hash('sha256', $token)
        ), ARRAY_A);
        if (!is_array($row) || $row['revoked_at'] !== null || strtotime((string) $row['access_expires_at'] . ' UTC') < time()) {
            return null;
        }
        $userId = (int) $row['user_id'];
        if (!self::userMayConnect($userId)) {
            return null;
        }
        if ($row['last_used_at'] === null || strtotime((string) $row['last_used_at'] . ' UTC') < time() - 300) {
            $wpdb->update($wpdb->prefix . 'ccrm_oauth_tokens', ['last_used_at' => current_time('mysql', true)], ['id' => $row['id']]);
        }

        return $userId;
    }

    /** @return list<array<string, mixed>> The user's active connections. */
    public function connections(int $userId): array
    {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT t.id, t.client_id, c.client_name, t.created_at, t.last_used_at, t.refresh_expires_at
             FROM {$wpdb->prefix}ccrm_oauth_tokens t LEFT JOIN {$wpdb->prefix}ccrm_oauth_clients c ON c.client_id = t.client_id
             WHERE t.user_id = %d AND t.revoked_at IS NULL AND t.refresh_expires_at > %s ORDER BY t.created_at DESC",
            $userId, current_time('mysql', true)
        ), ARRAY_A) ?: [];

        return array_map(static function (array $r): array {
            $r['id'] = Uuid::toString((string) $r['id']);
            return $r;
        }, $rows);
    }

    public function revokeConnection(int $userId, string $id): bool
    {
        global $wpdb;
        if (!Uuid::isValid($id)) {
            return false;
        }
        $done = (int) $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->prefix}ccrm_oauth_tokens SET revoked_at = %s WHERE id = %s AND user_id = %d AND revoked_at IS NULL",
            current_time('mysql', true), Uuid::toBytes($id), $userId
        ));
        if ($done > 0) {
            AuditLog::record('oauth_revoked', 'ccrm_oauth_tokens', $id, null, ['user_id' => $userId]);
        }

        return $done > 0;
    }

    /** @return array<string, mixed> */
    private function issueTokens(int $userId, string $clientId, ?string $replacesId): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'ccrm_oauth_tokens';
        $access = 'ccrm_at_' . bin2hex(random_bytes(32));
        $refresh = 'ccrm_rt_' . bin2hex(random_bytes(32));
        $now = time();
        if ($replacesId !== null) {
            // Refresh tokens rotate: the old pair stops working as soon as the new one exists.
            $wpdb->update($table, ['revoked_at' => gmdate('Y-m-d H:i:s', $now)], ['id' => $replacesId]);
        }
        $wpdb->insert($table, [
            'id' => Uuid::v7Bytes(),
            'client_id' => $clientId,
            'user_id' => $userId,
            'access_hash' => hash('sha256', $access),
            'refresh_hash' => hash('sha256', $refresh),
            'scope' => self::SCOPE,
            'access_expires_at' => gmdate('Y-m-d H:i:s', $now + self::ACCESS_TTL),
            'refresh_expires_at' => gmdate('Y-m-d H:i:s', $now + self::REFRESH_TTL),
            'created_at' => gmdate('Y-m-d H:i:s', $now),
        ]);

        return ['access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL, 'refresh_token' => $refresh, 'scope' => self::SCOPE];
    }

    private static function tooMany(string $what, int $limit, int $window): bool
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : 'none';
        $key = 'ccrm_oauth_rl_' . $what . '_' . md5($ip);
        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return true;
        }
        set_transient($key, $count + 1, $window);

        return false;
    }
}
