<?php

declare(strict_types=1);

namespace ChickCRM\Mcp;

use ChickCRM\Security\TwoFactor;

/**
 * Serves the MCP endpoint (/mcp), the OAuth endpoints (/oauth/...) and their discovery documents
 * (/.well-known/...) before WordPress routes the request, so responses are exactly what the
 * protocols expect.
 */
final class Router
{
    public function __construct(private readonly OAuth $oauth = new OAuth())
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'dispatch'], 1);
    }

    public function dispatch(): void
    {
        $path = '/' . trim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH), '/');
        $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = '/' . ltrim(substr($path, strlen($base)), '/');
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';

        switch ($path) {
            case '/.well-known/oauth-protected-resource':
            case '/.well-known/oauth-protected-resource/mcp':
                $this->json(200, OAuth::resourceMetadata());
            case '/.well-known/oauth-authorization-server':
                $this->json(200, OAuth::serverMetadata());
            case '/oauth/register':
                if ($method !== 'POST') {
                    $this->json(405, ['error' => 'invalid_request']);
                }
                $body = json_decode((string) file_get_contents('php://input'), true);
                [$status, $data] = $this->oauth->register(is_array($body) ? $body : []);
                $this->json($status, $data);
            case '/oauth/token':
                if ($method !== 'POST') {
                    $this->json(405, ['error' => 'invalid_request']);
                }
                [$status, $data] = $this->oauth->token(self::formBody());
                $this->json($status, $data);
            case '/oauth/revoke':
                $p = self::formBody();
                if ($method === 'POST' && is_string($p['token'] ?? null)) {
                    $this->oauth->revokeByToken($p['token']);
                }
                $this->json(200, []);
            case '/oauth/authorize':
                $this->authorize($method);
            case '/mcp':
                $this->mcp($method);
        }
    }

    private function mcp(string $method): never
    {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
        if ($origin !== '' && !in_array(untrailingslashit($origin), ['https://claude.ai', OAuth::issuer()], true)) {
            $this->json(403, ['error' => 'Origin not allowed.']);
        }
        $userId = $this->oauth->userForAccessToken(self::bearer());
        if ($userId === null) {
            header('WWW-Authenticate: Bearer resource_metadata="' . OAuth::issuer() . '/.well-known/oauth-protected-resource", scope="' . OAuth::SCOPE . '"'
                . (self::bearer() !== '' ? ', error="invalid_token"' : ''));
            $this->json(401, ['error' => 'Sign in to Chick CRM to use this connector.']);
        }
        if ($method !== 'POST') {
            header('Allow: POST');
            $this->json(405, ['error' => 'Use POST.']);
        }
        wp_set_current_user($userId);
        $twoFactor = new TwoFactor();
        if ($twoFactor->isRequired($userId) && !$twoFactor->isEnabled($userId)) {
            $this->json(403, McpServer::error(null, -32001, 'Set up two-step login in the CRM first.'));
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, 2 * 1024 * 1024);
        $message = json_decode($raw, true, 64);
        if ($message === null && json_last_error() !== JSON_ERROR_NONE) {
            $this->json(400, McpServer::error(null, -32700, 'Parse error.'));
        }
        if (is_array($message) && array_is_list($message) && $message !== []) {
            $out = array_values(array_filter(array_map([McpServer::class, 'handle'], array_slice($message, 0, 20))));
            $out === [] ? $this->empty(202) : $this->json(200, $out);
        }
        $response = McpServer::handle($message);
        $response === null ? $this->empty(202) : $this->json(200, $response);
    }

    private function authorize(string $method): never
    {
        nocache_headers();
        $params = $method === 'POST' ? wp_unslash($_POST) : wp_unslash($_GET);
        $request = $this->oauth->checkAuthorizeRequest($params);
        if (is_string($request)) {
            $this->page('Cannot connect', '<p>' . esc_html($request) . '</p>', 400);
        }
        if (!is_user_logged_in()) {
            $here = OAuth::issuer() . '/oauth/authorize?' . http_build_query(array_intersect_key((array) $params, array_flip(['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'])));
            wp_safe_redirect(wp_login_url($here));
            exit;
        }
        $userId = get_current_user_id();
        $twoFactor = new TwoFactor();
        if (!OAuth::userMayConnect($userId)) {
            $this->page('Cannot connect', '<p>Your account cannot use the CRM.</p>', 403);
        }
        if ($twoFactor->isRequired($userId) && !$twoFactor->isEnabled($userId)) {
            $this->page('Two-step login needed', '<p>Set up two-step login in the CRM (Settings &amp; security) before connecting an app.</p>', 403);
        }
        $back = static function (array $query) use ($request): never {
            $sep = str_contains($request['redirect_uri'], '?') ? '&' : '?';
            $query += $request['state'] !== '' ? ['state' => $request['state']] : [];
            wp_redirect($request['redirect_uri'] . $sep . http_build_query($query + ['iss' => OAuth::issuer()]), 302);
            exit;
        };
        if ($method === 'POST') {
            if (!isset($params['_wpnonce']) || !wp_verify_nonce((string) $params['_wpnonce'], 'ccrm_oauth_authorize')) {
                $this->page('Cannot connect', '<p>This page expired. Start the connection again from Claude.</p>', 400);
            }
            if (($params['decision'] ?? '') !== 'allow') {
                $back(['error' => 'access_denied']);
            }
            $back(['code' => $this->oauth->issueCode($userId, $request['client']['client_id'], $request['redirect_uri'], $request['challenge'])]);
        }

        $hidden = '';
        foreach (['response_type', 'client_id', 'redirect_uri', 'code_challenge', 'code_challenge_method', 'state', 'scope', 'resource'] as $field) {
            if (isset($params[$field]) && is_string($params[$field])) {
                $hidden .= '<input type="hidden" name="' . esc_attr($field) . '" value="' . esc_attr($params[$field]) . '">';
            }
        }
        $user = wp_get_current_user();
        $host = (string) parse_url($request['redirect_uri'], PHP_URL_HOST);
        $loopback = in_array($host, ['localhost', '127.0.0.1'], true);
        $body = '<p><strong>' . esc_html($request['client']['client_name']) . '</strong> wants to use Chick CRM as <strong>' . esc_html($user->display_name) . '</strong>.</p>'
            . '<p>It will be able to search clients, read research and website checks, start research and send research results. '
            . 'Results always wait for your review: it cannot accept facts, send anything to clients or change money.</p>'
            . '<p class="ccrm-host">You will be sent back to <strong>' . esc_html($host) . '</strong>.'
            . ($loopback ? ' This is a program on your own computer (Claude Code). Only continue if you started this connection yourself.' : '') . '</p>'
            . '<form method="post" action="' . esc_url(OAuth::issuer() . '/oauth/authorize') . '">' . $hidden . wp_nonce_field('ccrm_oauth_authorize', '_wpnonce', false, false)
            . '<button name="decision" value="allow" class="primary">Allow</button> <button name="decision" value="deny">Deny</button></form>'
            . '<p class="small">You can disconnect it any time in Settings &amp; security.</p>';
        $this->page('Connect ' . $request['client']['client_name'], $body, 200);
    }

    private function page(string $title, string $body, int $status): never
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self' https://claude.ai http://localhost:* http://127.0.0.1:*; frame-ancestors 'none'; base-uri 'none'");
        header('X-Frame-Options: DENY');
        header('Referrer-Policy: no-referrer');
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . esc_html($title) . ' · Chick CRM</title><style>body{font-family:system-ui,sans-serif;background:#f6f6f4;color:#1d1d1b;margin:0;display:grid;place-items:center;min-height:100vh}'
            . 'main{background:#fff;border:1px solid #e3e2de;border-radius:8px;padding:2rem;max-width:30rem}h1{font-size:1.3rem;margin-top:0}'
            . 'button{font:inherit;padding:.55rem 1.2rem;border-radius:6px;border:1px solid #c9c7c1;background:#fff;cursor:pointer}'
            . 'button.primary{background:#c2410c;border-color:#c2410c;color:#fff}.small{font-size:.85rem;color:#6b6a66}</style></head><body><main>'
            . '<h1>' . esc_html($title) . '</h1>' . $body . '</main></body></html>';
        exit;
    }

    /** @param array<mixed> $data */
    private function json(int $status, array $data): never
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: application/json; charset=utf-8');
        header('X-Robots-Tag: noindex');
        echo $data === [] ? '{}' : wp_json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    private function empty(int $status): never
    {
        status_header($status);
        nocache_headers();
        exit;
    }

    /** @return array<string, mixed> */
    private static function formBody(): array
    {
        $type = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
        if (str_contains($type, 'application/json')) {
            $json = json_decode((string) file_get_contents('php://input'), true);
            return is_array($json) ? $json : [];
        }

        return wp_unslash($_POST);
    }

    private static function bearer(): string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if ($header === '' && function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strtolower((string) $name) === 'authorization') {
                    $header = (string) $value;
                }
            }
        }

        return preg_match('/^Bearer\s+(\S+)$/i', trim((string) $header), $m) === 1 ? $m[1] : '';
    }
}
