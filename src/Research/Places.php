<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Integrations\ApiKeys;

/**
 * Looks a business up on Google Maps (Places API, New) from its name, with a key that has the free
 * monthly allowance (about 1,000 lookups a month for these fields). Results are suggestions:
 * David picks the right business when several match, and every value stays editable.
 * Only the place ID is kept from Google itself; details are fetched again when needed.
 */
final class Places
{
    private const SEARCH = 'https://places.googleapis.com/v1/places:searchText';
    private const DETAILS = 'https://places.googleapis.com/v1/places/';
    private const FIELDS = ['id', 'displayName', 'formattedAddress', 'addressComponents', 'nationalPhoneNumber', 'internationalPhoneNumber',
        'websiteUri', 'googleMapsUri', 'primaryTypeDisplayName', 'regularOpeningHours', 'rating', 'userRatingCount', 'businessStatus'];

    public static function configured(): bool
    {
        return ApiKeys::source('places') !== null;
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{10,300}$/', $id) === 1;
    }

    /**
     * @return list<array<string, mixed>>|string Places found (raw API objects), or an error message.
     */
    public function search(string $name, ?string $location): array|string
    {
        $key = ApiKeys::get('places');
        if ($key === null) {
            return 'No Google Places key is set up.';
        }
        $response = wp_remote_post(self::SEARCH, [
            'timeout' => 12,
            'headers' => self::headers($key, 'places.'),
            'body' => (string) wp_json_encode([
                'textQuery' => trim($name . ($location !== null && $location !== '' ? ', ' . $location : '')),
                'languageCode' => 'fr',
                'regionCode' => 'CA',
                'pageSize' => 5,
            ]),
        ]);
        $json = self::decode($response, $key);
        if (is_string($json)) {
            return $json;
        }
        $places = is_array($json['places'] ?? null) ? $json['places'] : [];

        return array_values(array_filter($places, static fn (mixed $p): bool => is_array($p) && is_string($p['id'] ?? null) && self::validId($p['id'])));
    }

    /** @return array<string, mixed>|string The place, or an error message. */
    public function details(string $placeId): array|string
    {
        $key = ApiKeys::get('places');
        if ($key === null) {
            return 'No Google Places key is set up.';
        }
        if (!self::validId($placeId)) {
            return 'Not a Google place.';
        }
        $response = wp_remote_get(self::DETAILS . rawurlencode($placeId) . '?languageCode=fr&regionCode=CA', [
            'timeout' => 12,
            'headers' => self::headers($key, ''),
        ]);

        return self::decode($response, $key);
    }

    /**
     * A place as a business candidate row (what David sees when several businesses match).
     *
     * @param array<string, mixed> $place
     * @return array{name: string, address: ?string, phone: ?string, website_url: ?string, maps_url: ?string, place_id: string, source_url: ?string, note: ?string}
     */
    public static function toCandidate(array $place): array
    {
        $maps = self::str($place['googleMapsUri'] ?? null, 1000);
        $type = self::str($place['primaryTypeDisplayName']['text'] ?? null, 100);
        $status = self::str($place['businessStatus'] ?? null, 40);
        $note = trim(implode(' · ', array_filter([
            $type,
            is_numeric($place['rating'] ?? null) ? sprintf('%.1f★ (%d reviews)', (float) $place['rating'], (int) ($place['userRatingCount'] ?? 0)) : null,
            $status !== null && $status !== 'OPERATIONAL' ? ($status === 'CLOSED_PERMANENTLY' ? 'Permanently closed' : 'Temporarily closed') : null,
        ])));

        return [
            'name' => self::str($place['displayName']['text'] ?? null, 200) ?? 'Unnamed place',
            'address' => self::str($place['formattedAddress'] ?? null, 300),
            'phone' => self::str($place['internationalPhoneNumber'] ?? ($place['nationalPhoneNumber'] ?? null), 50),
            'website_url' => FactFields::normalizeUrl((string) ($place['websiteUri'] ?? '')),
            'maps_url' => $maps,
            'place_id' => (string) $place['id'],
            'source_url' => $maps,
            'note' => $note !== '' ? mb_substr($note, 0, 500) : null,
        ];
    }

    /**
     * Facts from a place. Each points to its Google Maps listing.
     *
     * @param array<string, mixed> $place
     * @return list<array{field_key: string, value: string, source_url: ?string, evidence_quote: ?string, inferred: bool, source_type: string}>
     */
    public static function toFacts(array $place): array
    {
        $maps = self::str($place['googleMapsUri'] ?? null, 1000);
        $raw = [];
        $raw['business.name'] = self::str($place['displayName']['text'] ?? null, 200);
        $raw['business.industry'] = self::str($place['primaryTypeDisplayName']['text'] ?? null, 200);
        $raw['contact.phone'] = self::str($place['internationalPhoneNumber'] ?? ($place['nationalPhoneNumber'] ?? null), 50);
        $raw['website.url'] = self::str($place['websiteUri'] ?? null, 500);
        $raw['social.google_business'] = $maps;

        $parts = [];
        foreach (is_array($place['addressComponents'] ?? null) ? $place['addressComponents'] : [] as $c) {
            if (!is_array($c) || !is_array($c['types'] ?? null)) {
                continue;
            }
            foreach ($c['types'] as $t) {
                if (is_string($t) && !isset($parts[$t])) {
                    $parts[$t] = ['long' => self::str($c['longText'] ?? null, 200), 'short' => self::str($c['shortText'] ?? null, 50)];
                }
            }
        }
        $street = trim(($parts['street_number']['long'] ?? '') . ' ' . ($parts['route']['long'] ?? ''));
        if (isset($parts['subpremise']['long']) && $street !== '') {
            $street = $parts['subpremise']['long'] . '-' . $street;
        }
        $raw['contact.address'] = $street !== '' ? $street : null;
        $raw['location.city'] = $parts['locality']['long'] ?? ($parts['postal_town']['long'] ?? null);
        $raw['location.region'] = $parts['administrative_area_level_1']['short'] ?? null;
        $raw['location.country'] = $parts['country']['short'] ?? null;
        $hours = $place['regularOpeningHours']['weekdayDescriptions'] ?? null;
        $raw['business.hours'] = is_array($hours) ? self::str(implode('; ', array_filter($hours, 'is_string')), 500) : null;
        $raw['reviews.rating'] = is_numeric($place['rating'] ?? null)
            ? sprintf('%.1f / 5 from %d Google reviews', (float) $place['rating'], (int) ($place['userRatingCount'] ?? 0)) : null;

        $facts = [];
        foreach ($raw as $field => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            [$normalized] = FactFields::normalize($field, $value);
            if ($normalized === null) {
                continue;
            }
            $facts[] = [
                'field_key' => $field,
                'value' => $normalized,
                'source_url' => $maps,
                'evidence_quote' => 'Google Maps listing',
                'inferred' => false,
                'source_type' => 'places',
            ];
        }

        return $facts;
    }

    /** @return array<string, string> */
    private static function headers(string $key, string $prefix): array
    {
        return [
            'Content-Type' => 'application/json',
            'X-Goog-Api-Key' => $key,
            'X-Goog-FieldMask' => implode(',', array_map(static fn (string $f): string => $prefix . $f, self::FIELDS)),
        ];
    }

    /**
     * @param array<string, mixed>|\WP_Error $response
     * @return array<string, mixed>|string
     */
    private static function decode(array|\WP_Error $response, string $key): array|string
    {
        if (is_wp_error($response)) {
            return 'Google did not answer in time.';
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status !== 200 || !is_array($json)) {
            $message = is_array($json) && is_string($json['error']['message'] ?? null) ? $json['error']['message'] : 'HTTP ' . $status;
            return 'Google refused the lookup (' . mb_substr(str_replace($key, '…', $message), 0, 200) . ').';
        }

        return $json;
    }

    private static function str(mixed $value, int $max): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim(strip_tags($value));

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
