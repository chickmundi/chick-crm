<?php

declare(strict_types=1);

namespace ChickCRM\Reports;

use ChickCRM\Research\FactFields;

/**
 * Turns what the CRM knows about a client into report sections. Pure: it reads only the context it
 * is given and never invents anything. Only verified facts are used, every statement carries a
 * numbered source, and what is missing becomes a question for the client instead of a guess.
 *
 * Section bodies are plain text: blank lines split paragraphs, "- " starts a bullet, "[n]" cites
 * source n.
 */
final class ReportBuilder
{
    public const SECTION_KEYS = ['summary', 'offer', 'contact', 'presence', 'website', 'speed', 'competitors', 'recommendations', 'open_questions', 'notes'];

    /** Findings whose recommendations come first, in this order. */
    private const REC_ORDER = ['https', 'viewport', 'broken_pages', 'title_missing', 'contact_form', 'schema', 'description_missing',
        'title_length', 'title_duplicate', 'description_duplicate', 'thin_content', 'alt_text', 'lang', 'sitemap', 'robots'];

    /** Fields a website project needs: when none is verified, ask the client. */
    private const NEEDED = ['business.description', 'business.services', 'business.audience', 'business.service_areas', 'contact.phone',
        'contact.email', 'contact.address', 'business.hours', 'website.url', 'brand.colors', 'brand.logo_url', 'brand.tone'];

    /** @var list<array{n: int, label: string, url: ?string}> */
    private array $sources = [];

    /** @var array<string, int> */
    private array $sourceIndex = [];

    private string $lang = 'en';

    /**
     * @param array{
     *   client: array<string, mixed>,
     *   facts: list<array<string, mixed>>,
     *   checks?: array<string, mixed>|null,
     *   speed?: array{mobile?: array<string, mixed>|null, desktop?: array<string, mixed>|null},
     *   competitors?: list<array<string, mixed>>
     * } $context
     * @param list<string>|null $only Section keys to build (null: all)
     * @param list<array{n: int, label: string, url: ?string}> $existingSources Sources already numbered in the report being refreshed
     * @return array{title: string, sections: list<array{key: string, title: string, body: string, edited: bool}>, sources: list<array{n: int, label: string, url: ?string}>}
     */
    public static function build(array $context, string $lang, ?array $only = null, array $existingSources = []): array
    {
        $builder = new self();
        $builder->lang = ReportText::language($lang);
        foreach ($existingSources as $source) {
            $builder->sources[] = $source;
            $builder->sourceIndex[self::sourceKey($source['url'], $source['label'])] = $source['n'];
        }

        $facts = [];
        foreach ($context['facts'] as $fact) {
            if (($fact['status'] ?? '') !== 'verified' || !empty($fact['superseded_by'])) {
                continue;
            }
            $facts[(string) $fact['field_key']][] = $fact;
        }

        $sections = [];
        foreach (self::SECTION_KEYS as $key) {
            if ($only !== null && !in_array($key, $only, true)) {
                continue;
            }
            $body = match ($key) {
                'summary' => $builder->summary($facts),
                'offer' => $builder->fieldList($facts, ['business.services', 'business.service_areas', 'business.audience', 'business.differentiators', 'business.claims'], 'offer'),
                'contact' => $builder->fieldList($facts, ['contact.address', 'location.city', 'location.region', 'location.country', 'contact.phone', 'contact.email', 'business.hours', 'website.url'], 'contact'),
                'presence' => $builder->presence($facts),
                'website' => $builder->website($context['checks'] ?? null, $facts),
                'speed' => $builder->speed($context['speed'] ?? []),
                'competitors' => $builder->competitors($context['competitors'] ?? []),
                'recommendations' => $builder->recommendations($context['checks'] ?? null, $context['speed'] ?? [], $facts, (string) ($context['client']['website_url'] ?? '')),
                'open_questions' => $builder->openQuestions($facts, $context['client']),
                default => '',
            };
            $sections[] = ['key' => $key, 'title' => ReportText::get('section.' . $key, $builder->lang), 'body' => $body, 'edited' => false];
        }

        return [
            'title' => sprintf(ReportText::get('title', $builder->lang), (string) ($context['client']['display_name'] ?? '')),
            'sections' => $sections,
            'sources' => $builder->sources,
        ];
    }

    /** @param array<string, list<array<string, mixed>>> $facts */
    private function summary(array $facts): string
    {
        $parts = [];
        foreach ($facts['business.description'] ?? [] as $fact) {
            $parts[] = $this->value($fact);
        }
        $list = $this->fieldList($facts, ['business.industry', 'business.legal_name', 'business.founded', 'business.size', 'website.platform', 'brand.colors', 'brand.tone'], null);
        if ($list !== '') {
            $parts[] = $list;
        }
        if ($parts === []) {
            $parts[] = ReportText::get('none.summary', $this->lang);
        }

        return implode("\n\n", $parts);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $facts
     * @param list<string> $keys
     */
    private function fieldList(array $facts, array $keys, ?string $emptyKey): string
    {
        $lines = [];
        foreach ($keys as $key) {
            if (empty($facts[$key])) {
                continue;
            }
            $values = array_map(fn (array $f): string => $this->value($f), $facts[$key]);
            $lines[] = '- ' . $this->label($key) . $this->colon() . implode('; ', $values);
        }
        if ($lines === [] && $emptyKey !== null) {
            return ReportText::get('none.' . $emptyKey, $this->lang);
        }

        return implode("\n", $lines);
    }

    /** @param array<string, list<array<string, mixed>>> $facts */
    private function presence(array $facts): string
    {
        $keys = [];
        foreach (array_keys(FactFields::all()) as $key) {
            if (str_starts_with($key, 'social.')) {
                $keys[] = $key;
            }
        }
        $body = $this->fieldList($facts, [...$keys, 'reviews.rating', 'reviews.summary'], 'presence');

        return $body;
    }

    /**
     * @param array<string, mixed>|null $checks
     * @param array<string, list<array<string, mixed>>> $facts
     */
    private function website(?array $checks, array $facts): string
    {
        $issues = $this->fieldList($facts, ['website.issue'], null);
        if ($checks === null) {
            return trim(ReportText::get('none.website', $this->lang) . ($issues !== '' ? "\n\n" . $issues : ''));
        }
        $date = self::date((string) ($checks['created_at'] ?? ''));
        $n = $this->source((string) ($checks['url'] ?? ''), sprintf(ReportText::get('src.website_read', $this->lang), $date));
        $metrics = is_array($checks['metrics'] ?? null) ? $checks['metrics'] : [];
        $parts = [sprintf(ReportText::get('pages_read', $this->lang), (int) ($metrics['pages_read'] ?? 0), $date,
            (int) ($metrics['problem'] ?? 0), (int) ($metrics['warning'] ?? 0), (int) ($metrics['good'] ?? 0)) . " [{$n}]"];

        $data = is_array($checks['findings'] ?? null) ? $checks['findings'] : [];
        $platforms = array_values(array_filter((array) ($data['platforms'] ?? []), 'is_string'));
        if ($platforms !== []) {
            $parts[] = sprintf(ReportText::get('platform', $this->lang), implode(', ', $platforms)) . " [{$n}]";
        }
        $lines = [];
        $good = [];
        foreach ((array) ($data['findings'] ?? []) as $finding) {
            if (!is_array($finding)) {
                continue;
            }
            $level = (string) ($finding['level'] ?? '');
            $title = trim((string) ($finding['title'] ?? ''));
            if ($level === 'good') {
                $good[] = $title;
            } elseif ($level === 'problem' || $level === 'warning') {
                $detail = trim((string) ($finding['detail'] ?? ''));
                $lines[] = '- ' . ReportText::get('level.' . $level, $this->lang) . $this->colon() . $title . ($detail !== '' ? '. ' . $detail : '');
            }
        }
        if ($good !== []) {
            $lines[] = '- ' . ReportText::get('level.good', $this->lang) . $this->colon() . implode('; ', $good);
        }
        if ($lines !== []) {
            $parts[] = implode("\n", $lines);
        }
        if ($issues !== '') {
            $parts[] = $issues;
        }

        return implode("\n\n", $parts);
    }

    /** @param array{mobile?: array<string, mixed>|null, desktop?: array<string, mixed>|null} $speed */
    private function speed(array $speed): string
    {
        $lines = [];
        foreach (['mobile', 'desktop'] as $kind) {
            $audit = $speed[$kind] ?? null;
            if (!is_array($audit)) {
                continue;
            }
            $date = self::date((string) ($audit['created_at'] ?? ''));
            $n = $this->source('https://pagespeed.web.dev/', sprintf(ReportText::get('src.pagespeed', $this->lang), $date));
            $score = static fn (string $k): string => isset($audit[$k]) && $audit[$k] !== null ? (string) (int) $audit[$k] : '?';
            $lines[] = '- ' . sprintf(ReportText::get('speed.line', $this->lang), ReportText::get('speed.' . $kind, $this->lang),
                $score('performance'), $score('accessibility'), $score('seo'), $score('best_practices'), $date) . " [{$n}]";
        }
        if ($lines === []) {
            return ReportText::get('none.speed', $this->lang);
        }
        $body = implode("\n", $lines);
        $opportunities = is_array($speed['mobile']['findings'] ?? null) ? $speed['mobile']['findings'] : [];
        $fixes = [];
        foreach (array_slice($opportunities, 0, 5) as $o) {
            if (is_array($o) && is_string($o['title'] ?? null)) {
                $fixes[] = '- ' . $o['title'] . (is_string($o['display'] ?? null) && $o['display'] !== '' ? ' (' . $o['display'] . ')' : '');
            }
        }
        if ($fixes !== []) {
            $body .= "\n\n" . ReportText::get('speed.fix', $this->lang) . "\n" . implode("\n", $fixes);
        }

        return $body;
    }

    /** @param list<array<string, mixed>> $competitors */
    private function competitors(array $competitors): string
    {
        $lines = [];
        foreach ($competitors as $c) {
            if (($c['status'] ?? '') !== 'accepted') {
                continue;
            }
            $line = '- ' . trim((string) $c['name']);
            if (!empty($c['website_url'])) {
                $line .= ' (' . ReportText::get('competitor.site', $this->lang) . $this->colon() . $c['website_url'] . ')';
            }
            if (!empty($c['reason'])) {
                $line .= $this->colon() . trim((string) $c['reason']);
            }
            if (!empty($c['source_url'])) {
                $line .= ' [' . $this->source((string) $c['source_url'], $this->pageLabel((string) $c['source_url'])) . ']';
            }
            $lines[] = $line;
        }

        return $lines !== [] ? implode("\n", $lines) : ReportText::get('none.competitors', $this->lang);
    }

    /**
     * @param array<string, mixed>|null $checks
     * @param array{mobile?: array<string, mixed>|null, desktop?: array<string, mixed>|null} $speed
     * @param array<string, list<array<string, mixed>>> $facts
     */
    private function recommendations(?array $checks, array $speed, array $facts, string $clientWebsite): string
    {
        $lines = [];
        if ($checks === null && empty($facts['website.url']) && $clientWebsite === '') {
            $lines[] = '- ' . ReportText::get('rec.no_site', $this->lang);
        }
        $keys = [];
        $data = is_array($checks['findings'] ?? null) ? $checks['findings'] : [];
        foreach ((array) ($data['findings'] ?? []) as $finding) {
            if (is_array($finding) && in_array($finding['level'] ?? '', ['problem', 'warning'], true)) {
                $keys[(string) $finding['key']] = true;
            }
        }
        $mobile = $speed['mobile']['performance'] ?? null;
        $speedLine = is_int($mobile) && $mobile < 50 ? '- ' . sprintf(ReportText::get('rec.speed', $this->lang), $mobile) : null;
        foreach (self::REC_ORDER as $i => $key) {
            if ($i === 2 && $speedLine !== null) {
                $lines[] = $speedLine;
                $speedLine = null;
            }
            if (isset($keys[$key]) && ReportText::has('rec.' . $key)) {
                $lines[] = '- ' . ReportText::get('rec.' . $key, $this->lang);
            }
        }
        if ($speedLine !== null) {
            $lines[] = $speedLine;
        }

        return $lines !== [] ? implode("\n", $lines) : ReportText::get('none.recommendations', $this->lang);
    }

    /**
     * @param array<string, list<array<string, mixed>>> $facts
     * @param array<string, mixed> $client
     */
    private function openQuestions(array $facts, array $client): string
    {
        $lines = [];
        foreach (self::NEEDED as $key) {
            // A detail already on the client record (typed in by hand) is known too.
            $clientField = FactFields::get($key)['client'] ?? null;
            $onRecord = $clientField !== null && trim((string) ($client[$clientField] ?? '')) !== '';
            if (empty($facts[$key]) && !$onRecord) {
                $lines[] = '- ' . $this->label($key);
            }
        }
        $social = array_filter(array_keys($facts), static fn (string $k): bool => str_starts_with($k, 'social.'));
        if ($social === []) {
            $lines[] = '- ' . ReportText::field('social.any', $this->lang, 'Social profiles');
        }

        return $lines !== [] ? implode("\n", $lines) : ReportText::get('none.open_questions', $this->lang);
    }

    /** @param array<string, mixed> $fact */
    private function value(array $fact): string
    {
        $value = trim(preg_replace('/\s+/', ' ', (string) $fact['value']) ?? '');
        // A "[n]" typed into a value would look like a citation.
        $value = preg_replace('/\[(\d+)\]/', '($1)', $value) ?? $value;
        $url = is_string($fact['source_url'] ?? null) && $fact['source_url'] !== '' ? $fact['source_url'] : null;
        $label = match ((string) ($fact['source_type'] ?? '')) {
            'places' => ReportText::get('src.places', $this->lang),
            'user' => ReportText::get('src.user', $this->lang),
            'wizard' => ReportText::get('src.wizard', $this->lang),
            default => $url !== null ? $this->pageLabel($url) : ReportText::get('src.user', $this->lang),
        };

        return $value . ' [' . $this->source($url, $label) . ']';
    }

    /** French puts a (non-breaking) space before a colon. */
    private function colon(): string
    {
        return $this->lang === 'fr' ? "\u{00A0}: " : ': ';
    }

    private function pageLabel(string $url): string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);

        return sprintf(ReportText::get('src.page', $this->lang), preg_replace('/^www\./', '', $host) ?: $url);
    }

    private function label(string $key): string
    {
        $field = FactFields::get($key);

        return ReportText::field($key, $this->lang, $field['label'] ?? $key);
    }

    /** Number of a source, adding it to the list the first time it is cited. */
    private function source(?string $url, string $label): int
    {
        $url = $url !== null && $url !== '' ? $url : null;
        $key = self::sourceKey($url, $label);
        if (!isset($this->sourceIndex[$key])) {
            $n = count($this->sources) + 1;
            $this->sources[] = ['n' => $n, 'label' => $label, 'url' => $url];
            $this->sourceIndex[$key] = $n;
        }

        return $this->sourceIndex[$key];
    }

    private static function sourceKey(?string $url, string $label): string
    {
        return $url !== null ? 'u:' . $url : 'l:' . $label;
    }

    private static function date(string $mysql): string
    {
        return $mysql !== '' ? substr($mysql, 0, 10) : '';
    }
}
