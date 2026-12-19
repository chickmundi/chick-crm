<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Core\ValidationException;

/**
 * Checks an AI's research answer (pasted by David in manual mode, or sent by Claude later)
 * before anything is saved. The answer is untrusted data: only known fields in a fixed shape
 * are kept, every text is length-limited and stripped of markup, and bad items are skipped
 * with a reason instead of being "fixed".
 */
final class ResearchImport
{
    private const MAX_FACTS = 200;
    private const MAX_CANDIDATES = 10;
    private const MAX_COMPETITORS = 10;
    private const MAX_EVIDENCE = 1000;

    /**
     * @return array{
     *   official_website: ?string,
     *   candidates: list<array{name: string, address: ?string, phone: ?string, website_url: ?string, maps_url: ?string, source_url: ?string, note: ?string}>,
     *   facts: list<array{field_key: string, value: string, source_url: ?string, evidence_quote: ?string, inferred: bool}>,
     *   competitors: list<array{name: string, website_url: ?string, reason: ?string, source_url: ?string}>,
     *   skipped: list<string>
     * }
     */
    public static function parse(string $raw): array
    {
        $data = self::decode($raw);
        $skipped = [];

        $official = null;
        if (isset($data['official_website']) && is_string($data['official_website']) && $data['official_website'] !== '') {
            $official = FactFields::normalizeUrl($data['official_website']);
            if ($official === null) {
                $skipped[] = 'official_website: not a web address.';
            }
        }

        $candidates = [];
        foreach (self::listOf($data, 'candidates', self::MAX_CANDIDATES, $skipped) as $i => $item) {
            $name = self::text($item['name'] ?? null, 200);
            if ($name === null) {
                $skipped[] = sprintf('candidates[%d]: no name.', $i);
                continue;
            }
            $candidates[] = [
                'name' => $name,
                'address' => self::text($item['address'] ?? null, 300),
                'phone' => self::text($item['phone'] ?? null, 50),
                'website_url' => self::url($item['website_url'] ?? null),
                'maps_url' => self::url($item['maps_url'] ?? null),
                'source_url' => self::url($item['source_url'] ?? null),
                'note' => self::text($item['note'] ?? null, 500),
            ];
        }

        $facts = [];
        foreach (self::listOf($data, 'facts', self::MAX_FACTS, $skipped) as $i => $item) {
            $field = is_string($item['field'] ?? null) ? trim($item['field']) : '';
            if (!FactFields::researchable($field)) {
                $skipped[] = sprintf('facts[%d]: unknown field "%s".', $i, mb_substr($field, 0, 60));
                continue;
            }
            $rawValue = $item['value'] ?? null;
            if (!is_string($rawValue) && !is_int($rawValue) && !is_float($rawValue)) {
                $skipped[] = sprintf('facts[%d] %s: value must be text.', $i, $field);
                continue;
            }
            [$value, $error] = FactFields::normalize($field, (string) $rawValue);
            if ($value === null) {
                $skipped[] = sprintf('facts[%d] %s: %s', $i, $field, $error);
                continue;
            }
            $sourceUrl = self::url($item['source_url'] ?? null);
            $evidence = self::text($item['evidence'] ?? null, self::MAX_EVIDENCE);
            $inferred = ($item['inferred'] ?? false) === true || $sourceUrl === null || $evidence === null;
            if ($inferred && str_starts_with($field, 'social.')) {
                $skipped[] = sprintf('facts[%d] %s: social profiles need the page where the link was found and a quote; guesses are not saved.', $i, $field);
                continue;
            }
            $facts[] = [
                'field_key' => $field,
                'value' => $value,
                'source_url' => $inferred ? null : $sourceUrl,
                'evidence_quote' => $evidence,
                'inferred' => $inferred,
            ];
        }

        $competitors = [];
        foreach (self::listOf($data, 'competitors', self::MAX_COMPETITORS, $skipped) as $i => $item) {
            $name = self::text($item['name'] ?? null, 200);
            if ($name === null) {
                $skipped[] = sprintf('competitors[%d]: no name.', $i);
                continue;
            }
            $competitors[] = [
                'name' => $name,
                'website_url' => self::url($item['website_url'] ?? null),
                'reason' => self::text($item['reason'] ?? null, 500),
                'source_url' => self::url($item['source_url'] ?? null),
            ];
        }

        if ($official === null && $candidates === [] && $facts === [] && $competitors === []) {
            throw new ValidationException(['answer' => 'The answer has nothing to save.' . ($skipped !== [] ? ' ' . implode(' ', array_slice($skipped, 0, 5)) : '')]);
        }

        return ['official_website' => $official, 'candidates' => $candidates, 'facts' => $facts, 'competitors' => $competitors, 'skipped' => $skipped];
    }

    /** @return array<string, mixed> */
    private static function decode(string $raw): array
    {
        if (strlen($raw) > 500_000) {
            throw new ValidationException(['answer' => 'The answer is too long (over 500 KB).']);
        }
        // AI chats often wrap JSON in ```json fences or add a sentence around it: take the outermost object.
        $start = strpos($raw, '{');
        $end = strrpos($raw, '}');
        if ($start === false || $end === false || $end <= $start) {
            throw new ValidationException(['answer' => 'No JSON object found. Paste the whole answer, starting with {.']);
        }
        $data = json_decode(substr($raw, $start, $end - $start + 1), true, 16);
        if (!is_array($data) || array_is_list($data)) {
            throw new ValidationException(['answer' => 'The JSON could not be read: ' . json_last_error_msg() . '.']);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $skipped
     * @return list<array<string, mixed>>
     */
    private static function listOf(array $data, string $key, int $max, array &$skipped): array
    {
        $list = $data[$key] ?? [];
        if (!is_array($list) || !array_is_list($list)) {
            $skipped[] = sprintf('%s: must be a list.', $key);
            return [];
        }
        if (count($list) > $max) {
            $skipped[] = sprintf('%s: only the first %d were kept.', $key, $max);
            $list = array_slice($list, 0, $max);
        }

        return array_values(array_filter($list, 'is_array'));
    }

    private static function text(mixed $value, int $max): ?string
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags((string) $value)) ?? '');

        return $text === '' ? null : mb_substr($text, 0, $max);
    }

    private static function url(mixed $value): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        $url = FactFields::normalizeUrl($value);

        return $url !== null && strlen($url) <= 1000 ? $url : null;
    }
}
