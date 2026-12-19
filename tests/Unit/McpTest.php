<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Mcp\McpServer;
use ChickCRM\Mcp\OAuth;
use ChickCRM\Mcp\Tools;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/wp-url-stubs.php';

final class McpTest extends TestCase
{
    public function testDiscoveryDocumentsPointAtEachOther(): void
    {
        $resource = OAuth::resourceMetadata();
        $server = OAuth::serverMetadata();
        self::assertSame('https://crm.example.test/mcp', $resource['resource']);
        self::assertSame([$server['issuer']], $resource['authorization_servers']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
        self::assertSame('https://crm.example.test/oauth/register', $server['registration_endpoint']);
        self::assertSame(['none'], $server['token_endpoint_auth_methods_supported']);
    }

    public function testOnlyClaudeCallbacksAreAccepted(): void
    {
        self::assertTrue(OAuth::redirectAllowed('https://claude.ai/api/mcp/auth_callback'));
        self::assertTrue(OAuth::redirectAllowed('http://localhost:3118/callback'));
        self::assertTrue(OAuth::redirectAllowed('http://127.0.0.1/callback'));
        self::assertFalse(OAuth::redirectAllowed('https://evil.example/api/mcp/auth_callback'));
        self::assertFalse(OAuth::redirectAllowed('https://claude.ai.evil.example/api/mcp/auth_callback'));
        self::assertFalse(OAuth::redirectAllowed('http://localhost.evil.example/callback'));
        self::assertFalse(OAuth::redirectAllowed('https://claude.ai/api/mcp/auth_callback?x=1'));

        self::assertTrue(OAuth::redirectMatches('http://localhost:5555/callback', ['http://localhost:3118/callback']));
        self::assertFalse(OAuth::redirectMatches('http://127.0.0.1:5555/callback', ['http://localhost:3118/callback']));
        self::assertFalse(OAuth::redirectMatches('https://claude.ai/api/mcp/auth_callback', ['http://localhost:3118/callback']));
    }

    public function testPkce(): void
    {
        $verifier = str_repeat('a1B2c3D4e5', 5);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        self::assertTrue(OAuth::pkceMatches($verifier, $challenge));
        self::assertFalse(OAuth::pkceMatches($verifier . 'x', $challenge));
        self::assertFalse(OAuth::pkceMatches('short', $challenge));
    }

    public function testProtocolBasics(): void
    {
        $init = McpServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18']]);
        self::assertSame('2025-06-18', $init['result']['protocolVersion']);
        self::assertArrayHasKey('tools', $init['result']['capabilities']);
        self::assertStringContainsString('untrusted', $init['result']['instructions']);
        $unknown = McpServer::handle(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'initialize', 'params' => ['protocolVersion' => '1999-01-01']]);
        self::assertSame(McpServer::VERSIONS[0], $unknown['result']['protocolVersion']);
        self::assertNull(McpServer::handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']));
        self::assertSame(-32601, McpServer::handle(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'nope'])['error']['code']);
        self::assertSame(-32600, McpServer::handle(['id' => 4])['error']['code']);
        self::assertEquals(new \stdClass(), McpServer::handle(['jsonrpc' => '2.0', 'id' => 5, 'method' => 'ping'])['result']);
    }

    public function testToolListHasNoWayToAcceptFacts(): void
    {
        $list = McpServer::handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
        $names = array_column($list['result']['tools'], 'name');
        self::assertSame(['search_clients', 'get_client', 'list_research', 'get_research', 'get_build_prompt', 'start_research', 'submit_research'], $names);
        foreach (Tools::definitions() as $tool) {
            self::assertSame('object', $tool['inputSchema']['type']);
            self::assertStringNotContainsStringIgnoringCase('accept', $tool['name']);
        }
    }
}
