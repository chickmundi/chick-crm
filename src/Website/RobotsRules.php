<?php

declare(strict_types=1);

namespace ChickCRM\Website;

/**
 * The subset of robots.txt the reader respects: the group for our user agent (or "*"),
 * Allow/Disallow with "*" and "$" patterns, longest match wins, and Sitemap lines.
 */
final class RobotsRules
{
    /**
     * @param list<array{allow: bool, pattern: string}> $rules
     * @param list<string> $sitemaps
     */
    private function __construct(private readonly array $rules, public readonly array $sitemaps)
    {
    }

    public static function allowAll(): self
    {
        return new self([], []);
    }

    public static function parse(string $txt, string $agentToken): self
    {
        $groups = [];
        $sitemaps = [];
        $agents = [];
        $inRules = false;
        foreach (preg_split('/\r\n|\r|\n/', substr($txt, 0, 500000)) ?: [] as $line) {
            $line = trim(explode('#', $line, 2)[0]);
            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }
            [$field, $value] = array_map('trim', explode(':', $line, 2));
            $field = strtolower($field);
            if ($field === 'sitemap') {
                if (preg_match('#^https?://#i', $value) === 1) {
                    $sitemaps[] = $value;
                }
                continue;
            }
            if ($field === 'user-agent') {
                if ($inRules) {
                    $agents = [];
                    $inRules = false;
                }
                $agents[] = strtolower($value);
                continue;
            }
            if ($field === 'allow' || $field === 'disallow') {
                $inRules = true;
                foreach ($agents as $agent) {
                    if ($value !== '') {
                        $groups[$agent][] = ['allow' => $field === 'allow', 'pattern' => $value];
                    } else {
                        $groups[$agent] ??= [];
                    }
                }
            }
        }
        $token = strtolower($agentToken);
        $rules = null;
        foreach ($groups as $agent => $groupRules) {
            if ($agent !== '*' && $agent !== '' && str_contains($token, $agent)) {
                $rules = $groupRules;
            }
        }

        return new self($rules ?? $groups['*'] ?? [], array_slice(array_values(array_unique($sitemaps)), 0, 10));
    }

    /** @param string $path Path plus query, starting with "/". */
    public function allows(string $path): bool
    {
        $best = null;
        $bestLen = -1;
        foreach ($this->rules as $rule) {
            if (self::matches($rule['pattern'], $path)) {
                $len = strlen($rule['pattern']);
                // Longest match wins; on a tie Allow wins.
                if ($len > $bestLen || ($len === $bestLen && $rule['allow'])) {
                    $best = $rule['allow'];
                    $bestLen = $len;
                }
            }
        }

        return $best ?? true;
    }

    private static function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $core = $anchored ? substr($pattern, 0, -1) : $pattern;
        $regex = '#^' . str_replace('\*', '.*', preg_quote($core, '#')) . ($anchored ? '$' : '') . '#';

        return preg_match($regex, $path) === 1;
    }
}
