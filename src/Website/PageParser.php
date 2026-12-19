<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Research\FactFields;

/**
 * Reads one fetched HTML page into plain data: text, headings, links and the technical signals the
 * site checks need. The HTML is untrusted: it is parsed with network access off, never rendered,
 * and only text and absolute http(s) links come out.
 */
final class PageParser
{
    private const MAX_TEXT = 60000;
    private const SHARE_PATTERNS = ['/sharer', '/share', 'intent/', 'sharearticle', '/dialog/', '/plugins/', 'hashtag/', '/p/'];

    /**
     * @return array{
     *   title: ?string, description: ?string, lang: ?string, canonical: ?string, viewport: bool, generator: ?string,
     *   h1: list<string>, h2: list<string>, text: string, links: list<string>, social: array<string, string>,
     *   emails: list<string>, phones: list<string>, schema_types: list<string>, forms: int,
     *   images: int, images_without_alt: int, platform_hints: list<string>
     * }
     */
    public static function parse(string $html, string $pageUrl): array
    {
        $doc = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new \DOMXPath($doc);

        $meta = static function (string $attr, string $name) use ($xpath): ?string {
            $node = self::first($xpath, sprintf('//meta[translate(@%s,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="%s"]/@content', $attr, $name));
            return $node !== null ? self::clean($node->nodeValue ?? '', 500) : null;
        };

        $schemaTypes = [];
        foreach ($xpath->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $json = json_decode((string) $script->textContent, true, 32);
            foreach (self::schemaTypes($json) as $type) {
                $schemaTypes[$type] = true;
            }
        }
        $platform = [];
        $rawLower = strtolower(substr($html, 0, 400000));
        foreach (['/wp-content/' => 'WordPress', 'cdn.shopify.com' => 'Shopify', 'static.wixstatic.com' => 'Wix', 'squarespace.com' => 'Squarespace', 'webflow.com' => 'Webflow', '/woocommerce' => 'WooCommerce', 'elementor' => 'Elementor'] as $needle => $name) {
            if (str_contains($rawLower, $needle)) {
                $platform[] = $name;
            }
        }

        // Remove what is not readable text before taking the text.
        foreach (['//script', '//style', '//noscript', '//template', '//svg', '//iframe'] as $q) {
            $found = $xpath->query($q);
            foreach ($found !== false ? iterator_to_array($found) : [] as $node) {
                $node->parentNode?->removeChild($node);
            }
        }

        $links = [];
        $social = [];
        $emails = [];
        $phones = [];
        foreach ($xpath->query('//a[@href]') ?: [] as $a) {
            if (!$a instanceof \DOMElement) {
                continue;
            }
            $href = trim($a->getAttribute('href'));
            $lower = strtolower($href);
            if (str_starts_with($lower, 'mailto:')) {
                $email = strtolower(trim(rawurldecode(explode('?', substr($href, 7))[0])));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                    $emails[$email] = true;
                }
                continue;
            }
            if (str_starts_with($lower, 'tel:')) {
                $phone = trim(rawurldecode(substr($href, 4)));
                if (preg_match('/^\+?[\d\s().-]{7,20}$/', $phone) === 1) {
                    $phones[$phone] = true;
                }
                continue;
            }
            $abs = self::absolute($href, $pageUrl);
            if ($abs === null) {
                continue;
            }
            $links[$abs] = true;
            $host = (string) parse_url($abs, PHP_URL_HOST);
            foreach (FactFields::all() as $key => $field) {
                if ($field['kind'] === 'social' && !isset($social[$key]) && FactFields::hostMatches($host, isset($field['platform']) ? (array) $field['platform'] : [])
                    && self::looksLikeProfile($abs, $key)) {
                    $social[$key] = $abs;
                }
            }
        }

        $images = $xpath->query('//img');
        $missingAlt = 0;
        foreach ($images ?: [] as $img) {
            if ($img instanceof \DOMElement && trim($img->getAttribute('alt')) === '' && !$img->hasAttribute('role')) {
                $missingAlt++;
            }
        }
        $titleNode = self::first($xpath, '//title');
        $canonical = self::first($xpath, '//link[@rel="canonical"]/@href');
        $lang = self::first($xpath, '//html/@lang');
        $body = self::first($xpath, '//body');

        return [
            'title' => $titleNode !== null ? self::clean($titleNode->textContent, 300) : null,
            'description' => $meta('name', 'description'),
            'lang' => $lang !== null ? self::clean((string) $lang->nodeValue, 20) : null,
            'canonical' => $canonical !== null ? self::absolute((string) $canonical->nodeValue, $pageUrl) : null,
            'viewport' => $meta('name', 'viewport') !== null,
            'generator' => $meta('name', 'generator'),
            'h1' => self::texts($xpath, '//h1', 10),
            'h2' => self::texts($xpath, '//h2', 30),
            'text' => self::clean($body !== null ? $body->textContent : $doc->textContent, self::MAX_TEXT) ?? '',
            'links' => array_keys($links),
            'social' => $social,
            'emails' => array_slice(array_keys($emails), 0, 10),
            'phones' => array_slice(array_keys($phones), 0, 10),
            'schema_types' => array_slice(array_keys($schemaTypes), 0, 20),
            'forms' => ($forms = $xpath->query('//form')) !== false ? $forms->length : 0,
            'images' => $images !== false ? $images->length : 0,
            'images_without_alt' => $missingAlt,
            'platform_hints' => $platform,
        ];
    }

    /** Resolves a link against the page URL; only http(s) links without credentials come back, without #fragments. */
    public static function absolute(string $href, string $base): ?string
    {
        $href = trim($href);
        if ($href === '' || str_starts_with($href, '#') || preg_match('#^(javascript|data|mailto|tel|sms|ftp):#i', $href) === 1) {
            return null;
        }
        $b = parse_url($base);
        if (!is_array($b) || !isset($b['scheme'], $b['host'])) {
            return null;
        }
        if (str_starts_with($href, '//')) {
            $href = $b['scheme'] . ':' . $href;
        } elseif (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) !== 1) {
            $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
            if (str_starts_with($href, '/')) {
                $href = $origin . $href;
            } else {
                $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/') ?? '/';
                $href = $origin . $dir . $href;
            }
        }
        $href = explode('#', $href)[0];
        $url = FactFields::normalizeUrl($href);
        if ($url === null) {
            return null;
        }
        // Collapse ./ and ../ segments.
        $parts = parse_url($url);
        $segments = [];
        foreach (explode('/', $parts['path'] ?? '/') as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '.') {
                $segments[] = $seg;
            }
        }
        $path = implode('/', $segments);

        return ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '') . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($path === '' ? '/' : (str_starts_with($path, '/') ? $path : '/' . $path))
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    private static function first(\DOMXPath $xpath, string $query): ?\DOMNode
    {
        $list = $xpath->query($query);

        return $list !== false ? $list->item(0) : null;
    }

    private static function looksLikeProfile(string $url, string $key): bool
    {
        $lower = strtolower($url);
        foreach (self::SHARE_PATTERNS as $pattern) {
            if (str_contains($lower, $pattern) && !($key === 'social.google_business' && str_contains($lower, '/maps'))) {
                return false;
            }
        }
        $path = trim((string) parse_url($url, PHP_URL_PATH), '/');
        if ($key === 'social.google_business') {
            return str_contains($lower, '/maps') || str_contains($lower, 'g.page') || str_contains($lower, 'goo.gl');
        }

        return $path !== '';
    }

    /** @return list<string> */
    private static function texts(\DOMXPath $xpath, string $query, int $max): array
    {
        $out = [];
        foreach ($xpath->query($query) ?: [] as $node) {
            $text = self::clean($node->textContent, 200);
            if ($text !== null) {
                $out[] = $text;
            }
            if (count($out) >= $max) {
                break;
            }
        }

        return $out;
    }

    /** @return list<string> */
    private static function schemaTypes(mixed $json): array
    {
        if (!is_array($json)) {
            return [];
        }
        $types = [];
        if (isset($json['@type'])) {
            foreach ((array) $json['@type'] as $t) {
                if (is_string($t) && preg_match('/^[A-Za-z]{2,60}$/', $t) === 1) {
                    $types[] = $t;
                }
            }
        }
        foreach (['@graph', 'mainEntity', 'itemListElement'] as $nested) {
            if (isset($json[$nested]) && is_array($json[$nested])) {
                foreach (array_is_list($json[$nested]) ? $json[$nested] : [$json[$nested]] as $item) {
                    array_push($types, ...self::schemaTypes($item));
                }
            }
        }
        if (array_is_list($json)) {
            foreach ($json as $item) {
                array_push($types, ...self::schemaTypes($item));
            }
        }

        return $types;
    }

    private static function clean(string $text, int $max): ?string
    {
        $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
