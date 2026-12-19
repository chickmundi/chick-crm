<?php

declare(strict_types=1);

namespace ChickCRM\Research;

/**
 * Confidence and starting status of a fact, set by rules rather than by the model's own opinion:
 * - the business's own website or map listing: high
 * - one third-party page: medium
 * - inferred, with no page behind it: low, and always an "AI assumption"
 * - typed by David (or a client's wizard answer): high and verified
 */
final class Provenance
{
    public const SOURCE_TYPES = ['web_page', 'places', 'pagespeed', 'upload', 'wizard', 'user', 'ai'];
    public const STATUSES = ['unverified', 'verified', 'ai_assumption', 'needs_confirmation', 'rejected'];
    public const CONFIDENCES = ['high', 'medium', 'low'];

    /** Hosts of map listings, which count like the official site. */
    private const LISTING_HOSTS = ['google.com', 'g.page', 'maps.app.goo.gl', 'goo.gl', 'maps.apple.com', 'bing.com'];

    /**
     * @return array{confidence: string, status: string}
     */
    public static function classify(string $sourceType, ?string $sourceUrl, ?string $officialUrl): array
    {
        if ($sourceType === 'user' || $sourceType === 'wizard') {
            return ['confidence' => 'high', 'status' => 'verified'];
        }
        if ($sourceType === 'ai' || $sourceUrl === null || $sourceUrl === '') {
            return ['confidence' => 'low', 'status' => 'ai_assumption'];
        }
        if ($sourceType === 'places' || $sourceType === 'pagespeed' || $sourceType === 'upload') {
            return ['confidence' => 'high', 'status' => 'unverified'];
        }
        $host = (string) parse_url($sourceUrl, PHP_URL_HOST);
        if (self::sameSite($host, $officialUrl) || self::isListing($sourceUrl)) {
            return ['confidence' => 'high', 'status' => 'unverified'];
        }

        return ['confidence' => 'medium', 'status' => 'unverified'];
    }

    /** Whether a host belongs to the official website (www and subdomains count). */
    public static function sameSite(string $host, ?string $officialUrl): bool
    {
        if ($officialUrl === null || $officialUrl === '' || $host === '') {
            return false;
        }
        $official = self::registrable((string) parse_url($officialUrl, PHP_URL_HOST));

        return $official !== '' && self::registrable($host) === $official;
    }

    private static function isListing(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = (string) parse_url($url, PHP_URL_PATH);
        foreach (self::LISTING_HOSTS as $listing) {
            if ($host === $listing || str_ends_with($host, '.' . $listing)) {
                // google.com counts only for map listings, not any Google page.
                return !in_array($listing, ['google.com', 'bing.com'], true) || str_starts_with($path, '/maps');
            }
        }

        return false;
    }

    /** Strips "www." and other leading labels down to name.tld, keeping common two-part endings like .co.uk or .qc.ca. */
    private static function registrable(string $host): string
    {
        $labels = explode('.', strtolower(trim($host, '.')));
        if (count($labels) < 2) {
            return '';
        }
        $two = implode('.', array_slice($labels, -2));
        $secondLevel = ['co.uk', 'org.uk', 'com.au', 'qc.ca', 'on.ca', 'bc.ca', 'ab.ca', 'co.cm', 'com.cm', 'co.za'];
        if (in_array($two, $secondLevel, true) && count($labels) >= 3) {
            return implode('.', array_slice($labels, -3));
        }

        return $two;
    }
}
