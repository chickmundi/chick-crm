<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Integrations\ApiKeys;
use ChickCRM\Research\Places;
use ChickCRM\Research\Provenance;
use PHPUnit\Framework\TestCase;

final class PlacesTest extends TestCase
{
    private const PLACE = [
        'id' => 'ChIJN1t_tDeuEmsRUsoyG83frY4',
        'displayName' => ['text' => 'Toitures ABC Inc.', 'languageCode' => 'fr'],
        'formattedAddress' => '1234 Rue Sainte-Catherine O, Montréal, QC H3G 1P1, Canada',
        'addressComponents' => [
            ['longText' => '1234', 'shortText' => '1234', 'types' => ['street_number']],
            ['longText' => 'Rue Sainte-Catherine Ouest', 'shortText' => 'Rue Sainte-Catherine O', 'types' => ['route']],
            ['longText' => 'Montréal', 'shortText' => 'Montréal', 'types' => ['locality', 'political']],
            ['longText' => 'Québec', 'shortText' => 'QC', 'types' => ['administrative_area_level_1', 'political']],
            ['longText' => 'Canada', 'shortText' => 'CA', 'types' => ['country', 'political']],
        ],
        'internationalPhoneNumber' => '+1 514-555-0100',
        'websiteUri' => 'https://www.toituresabc.ca/?utm_source=gmb',
        'googleMapsUri' => 'https://maps.google.com/?cid=123456789',
        'primaryTypeDisplayName' => ['text' => 'Couvreur'],
        'regularOpeningHours' => ['weekdayDescriptions' => ['lundi: 08:00–17:00', 'mardi: 08:00–17:00']],
        'rating' => 4.6,
        'userRatingCount' => 87,
        'businessStatus' => 'OPERATIONAL',
    ];

    public function testFactsFromAPlace(): void
    {
        $facts = array_column(Places::toFacts(self::PLACE), null, 'field_key');
        self::assertSame('Toitures ABC Inc.', $facts['business.name']['value']);
        self::assertSame('Couvreur', $facts['business.industry']['value']);
        self::assertSame('+1 514-555-0100', $facts['contact.phone']['value']);
        self::assertSame('1234 Rue Sainte-Catherine Ouest', $facts['contact.address']['value']);
        self::assertSame('Montréal', $facts['location.city']['value']);
        self::assertSame('QC', $facts['location.region']['value']);
        self::assertSame('CA', $facts['location.country']['value']);
        self::assertSame('https://www.toituresabc.ca/?utm_source=gmb', $facts['website.url']['value']);
        self::assertSame('https://maps.google.com/?cid=123456789', $facts['social.google_business']['value']);
        self::assertSame('lundi: 08:00–17:00; mardi: 08:00–17:00', $facts['business.hours']['value']);
        self::assertSame('4.6 / 5 from 87 Google reviews', $facts['reviews.rating']['value']);
        foreach ($facts as $f) {
            self::assertSame('places', $f['source_type']);
            self::assertFalse($f['inferred']);
            self::assertSame('https://maps.google.com/?cid=123456789', $f['source_url']);
        }
        self::assertSame(['confidence' => 'high', 'status' => 'unverified'], Provenance::classify('places', 'https://maps.google.com/?cid=1', null));
    }

    public function testMissingAndHostileValuesAreDropped(): void
    {
        $facts = Places::toFacts(['id' => 'ChIJxxxxxxxxxx', 'displayName' => ['text' => '<script>x</script>Shop'], 'websiteUri' => 'javascript:alert(1)', 'rating' => 'n/a']);
        $byKey = array_column($facts, null, 'field_key');
        self::assertSame('xShop', $byKey['business.name']['value']);
        self::assertArrayNotHasKey('website.url', $byKey);
        self::assertArrayNotHasKey('reviews.rating', $byKey);
        self::assertArrayNotHasKey('contact.phone', $byKey);
    }

    public function testCandidateRow(): void
    {
        $c = Places::toCandidate(self::PLACE + ['businessStatus' => 'CLOSED_PERMANENTLY']);
        self::assertSame('Toitures ABC Inc.', $c['name']);
        self::assertSame('ChIJN1t_tDeuEmsRUsoyG83frY4', $c['place_id']);
        self::assertSame('https://www.toituresabc.ca/?utm_source=gmb', $c['website_url']);
        self::assertSame('Couvreur · 4.6★ (87 reviews)', $c['note']);
        $closed = Places::toCandidate(['businessStatus' => 'CLOSED_PERMANENTLY'] + self::PLACE);
        self::assertStringContainsString('Permanently closed', (string) $closed['note']);
    }

    public function testIdsAndKeys(): void
    {
        self::assertTrue(Places::validId('ChIJN1t_tDeuEmsRUsoyG83frY4'));
        self::assertFalse(Places::validId('../../etc'));
        self::assertSame(['pagespeed', 'places'], array_keys(ApiKeys::SERVICES));
        self::assertTrue(ApiKeys::valid('AIzaSyD-abcdefghijklmnopqrstuvwxyz0123'));
    }
}
