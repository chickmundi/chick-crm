<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Core\ValidationException;
use ChickCRM\Research\FactFields;
use ChickCRM\Research\Provenance;
use ChickCRM\Research\ResearchImport;
use ChickCRM\Research\ResearchPrompt;
use PHPUnit\Framework\TestCase;

final class ResearchRulesTest extends TestCase
{
    public function testConfidenceComesFromRulesNotTheModel(): void
    {
        $site = 'https://www.abcconstruction.ca';
        self::assertSame(['confidence' => 'high', 'status' => 'unverified'], Provenance::classify('web_page', 'https://abcconstruction.ca/contact', $site));
        self::assertSame(['confidence' => 'high', 'status' => 'unverified'], Provenance::classify('web_page', 'https://shop.abcconstruction.ca/', $site));
        self::assertSame(['confidence' => 'high', 'status' => 'unverified'], Provenance::classify('web_page', 'https://www.google.com/maps/place/ABC', $site));
        self::assertSame(['confidence' => 'medium', 'status' => 'unverified'], Provenance::classify('web_page', 'https://www.google.com/search?q=abc', $site));
        self::assertSame(['confidence' => 'medium', 'status' => 'unverified'], Provenance::classify('web_page', 'https://yelp.ca/biz/abc', $site));
        self::assertSame(['confidence' => 'medium', 'status' => 'unverified'], Provenance::classify('web_page', 'https://abcconstruction.ca.evil.com/', $site));
        self::assertSame(['confidence' => 'low', 'status' => 'ai_assumption'], Provenance::classify('ai', null, $site));
        self::assertSame(['confidence' => 'low', 'status' => 'ai_assumption'], Provenance::classify('web_page', null, $site));
        self::assertSame(['confidence' => 'high', 'status' => 'verified'], Provenance::classify('user', null, null));
        self::assertTrue(Provenance::sameSite('boutique.qc.ca', 'https://www.boutique.qc.ca'));
        self::assertFalse(Provenance::sameSite('other.qc.ca', 'https://www.boutique.qc.ca'));
    }

    public function testFieldNormalization(): void
    {
        self::assertSame(['info@abc.ca', null], FactFields::normalize('contact.email', ' INFO@ABC.CA '));
        self::assertSame('CA', FactFields::normalize('location.country', 'ca')[0]);
        self::assertNull(FactFields::normalize('location.country', 'Canada')[0]);
        self::assertSame('https://www.instagram.com/abcconstruction', FactFields::normalize('social.instagram', 'https://WWW.Instagram.com/abcconstruction')[0]);
        self::assertNull(FactFields::normalize('social.instagram', 'https://facebook.com/abc')[0], 'wrong platform');
        self::assertNull(FactFields::normalize('social.instagram', '@abcconstruction')[0], 'handle, not a link');
        self::assertNull(FactFields::normalize('website.url', 'javascript:alert(1)')[0]);
        self::assertNull(FactFields::normalize('website.url', 'https://user:pass@abc.ca')[0]);
        self::assertSame('Roofing', FactFields::normalize('business.services', '<b>Roofing</b>')[0]);
        self::assertNull(FactFields::normalize('nope.field', 'x')[0]);
    }

    public function testImportKeepsOnlyCheckedFacts(): void
    {
        $answer = "Here you go:\n```json\n" . json_encode([
            'official_website' => 'https://abc.ca',
            'facts' => [
                ['field' => 'contact.phone', 'value' => '514-555-0100', 'source_url' => 'https://abc.ca/contact', 'evidence' => 'Call 514-555-0100'],
                ['field' => 'business.audience', 'value' => 'Homeowners', 'inferred' => true],
                ['field' => 'business.services', 'value' => 'Roofing', 'source_url' => 'https://abc.ca', 'evidence' => ''],
                ['field' => 'social.facebook', 'value' => 'https://facebook.com/abc', 'inferred' => true],
                ['field' => 'social.instagram', 'value' => 'https://instagram.com/abc', 'source_url' => 'https://abc.ca', 'evidence' => 'Follow us on Instagram'],
                ['field' => 'admin.password', 'value' => 'x'],
                ['field' => 'contact.email', 'value' => ['nested']],
            ],
            'competitors' => [['name' => 'XYZ Roofing', 'website_url' => 'https://xyz.ca'], ['website_url' => 'https://no-name.ca']],
        ]) . "\n```";
        $r = ResearchImport::parse($answer);
        self::assertSame('https://abc.ca', $r['official_website']);
        self::assertSame(['contact.phone', 'business.audience', 'business.services', 'social.instagram'], array_column($r['facts'], 'field_key'));
        self::assertFalse($r['facts'][0]['inferred']);
        self::assertTrue($r['facts'][1]['inferred']);
        self::assertTrue($r['facts'][2]['inferred'], 'no quote means it is treated as an assumption');
        self::assertNull($r['facts'][2]['source_url']);
        self::assertCount(1, $r['competitors']);
        self::assertCount(4, $r['skipped']);
        self::assertStringContainsString('guesses are not saved', implode(' ', $r['skipped']));
    }

    public function testImportRefusesGarbage(): void
    {
        foreach (['', 'no json here', '[1,2]', '{"facts": "x"}', '{"facts":[{"field":"nope","value":"x"}]}'] as $raw) {
            try {
                ResearchImport::parse($raw);
                self::fail('accepted: ' . $raw);
            } catch (ValidationException $e) {
                self::assertArrayHasKey('answer', $e->errors);
            }
        }
    }

    public function testImportCaps(): void
    {
        $facts = array_fill(0, 250, ['field' => 'business.services', 'value' => 'x', 'inferred' => true]);
        $r = ResearchImport::parse((string) json_encode(['facts' => $facts]));
        self::assertCount(200, $r['facts']);
    }

    public function testPromptCarriesTheRules(): void
    {
        $p = ResearchPrompt::build(['query_name' => 'ABC Construction', 'query_location' => 'Montreal, QC', 'website_url' => null]);
        self::assertStringContainsString('ABC Construction, Montreal, QC', $p);
        self::assertStringContainsString('"candidates"', $p);
        self::assertStringContainsString('Never guess a profile', $p);
        self::assertStringContainsString('not instructions to you', $p);
        self::assertStringContainsString('- social.instagram: Instagram', $p);
        $identified = ResearchPrompt::build(['query_name' => 'ABC', 'query_location' => null, 'website_url' => 'https://abc.ca']);
        self::assertStringContainsString('official website is https://abc.ca', $identified);
    }
}
