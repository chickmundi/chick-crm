<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Reports\ReportBuilder;
use ChickCRM\Reports\ReportPage;
use ChickCRM\Reports\ReportService;
use PHPUnit\Framework\TestCase;

final class ReportTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fact(string $key, string $value, string $type = 'web_page', ?string $url = 'https://example.ca/about', string $status = 'verified'): array
    {
        return ['field_key' => $key, 'value' => $value, 'source_type' => $type, 'source_url' => $url, 'status' => $status, 'superseded_by' => null];
    }

    /** @return array<string, mixed> */
    private static function context(): array
    {
        return [
            'client' => ['id' => 'x', 'display_name' => 'Boulangerie Test', 'website_url' => 'https://example.ca'],
            'facts' => [
                self::fact('business.description', 'Artisan bakery since 1998.'),
                self::fact('business.services', 'Bread'),
                self::fact('business.services', 'Cakes'),
                self::fact('contact.phone', '+1 819-555-0100', 'places', 'https://maps.google.com/?cid=1'),
                self::fact('contact.email', 'hello@example.ca', 'user', null),
                self::fact('social.facebook', 'https://facebook.com/boulangerie'),
                self::fact('business.audience', 'Guessed audience', 'ai', null, 'ai_assumption'),
            ],
            'checks' => [
                'url' => 'https://example.ca/',
                'created_at' => '2026-12-19 10:00:00',
                'metrics' => ['pages_read' => 12, 'problem' => 1, 'warning' => 1, 'good' => 2],
                'findings' => ['findings' => [
                    ['key' => 'viewport', 'level' => 'problem', 'title' => '2 page(s) are not set up for phones', 'detail' => ''],
                    ['key' => 'schema', 'level' => 'warning', 'title' => 'No structured data', 'detail' => 'Add it.'],
                    ['key' => 'https', 'level' => 'good', 'title' => 'The site uses HTTPS', 'detail' => ''],
                ], 'platforms' => ['WordPress']],
            ],
            'speed' => [
                'mobile' => ['performance' => 38, 'accessibility' => 80, 'seo' => 90, 'best_practices' => 70, 'created_at' => '2026-12-19 10:05:00',
                    'findings' => [['title' => 'Reduce unused JavaScript', 'display' => 'Save 1.2 s']]],
                'desktop' => null,
            ],
            'competitors' => [
                ['name' => 'Rival Bakery', 'website_url' => 'https://rival.ca', 'reason' => 'Same street', 'source_url' => 'https://maps.google.com/?cid=2', 'status' => 'accepted'],
                ['name' => 'Ignored', 'website_url' => null, 'reason' => null, 'source_url' => null, 'status' => 'suggested'],
            ],
        ];
    }

    /** @param list<array<string, mixed>> $sections */
    private static function body(array $sections, string $key): string
    {
        foreach ($sections as $s) {
            if ($s['key'] === $key) {
                return (string) $s['body'];
            }
        }
        self::fail('Missing section ' . $key);
    }

    public function testBuildsSectionsFromVerifiedFactsOnlyWithSources(): void
    {
        $r = ReportBuilder::build(self::context(), 'en');
        self::assertSame('Research report: Boulangerie Test', $r['title']);
        self::assertSame(ReportBuilder::SECTION_KEYS, array_column($r['sections'], 'key'));

        $summary = self::body($r['sections'], 'summary');
        self::assertStringContainsString('Artisan bakery since 1998. [1]', $summary);
        $offer = self::body($r['sections'], 'offer');
        self::assertStringContainsString('- Service or product: Bread [1]; Cakes [1]', $offer);
        self::assertStringNotContainsString('Guessed audience', implode("\n", array_column($r['sections'], 'body')));

        $sources = array_column($r['sources'], 'label', 'n');
        self::assertSame('Web page on example.ca', $sources[1]);
        self::assertContains('Google Maps listing', $sources);
        self::assertContains('Confirmed by Chick Service', $sources);
        // Each source is listed once even when cited several times.
        self::assertSame(count($r['sources']), count(array_unique(array_map(static fn ($s) => ($s['url'] ?? '') . $s['label'], $r['sources']))));
    }

    public function testWebsiteSpeedCompetitorsAndRecommendations(): void
    {
        $r = ReportBuilder::build(self::context(), 'en');
        $website = self::body($r['sections'], 'website');
        self::assertStringContainsString('12 pages read on 2026-12-19. 1 problems, 1 warnings, 2 things done well.', $website);
        self::assertStringContainsString('- Problem: 2 page(s) are not set up for phones', $website);
        self::assertStringContainsString('Built with: WordPress', $website);

        $speed = self::body($r['sections'], 'speed');
        self::assertStringContainsString('Phone: performance 38/100', $speed);
        self::assertStringContainsString('- Reduce unused JavaScript (Save 1.2 s)', $speed);

        $competitors = self::body($r['sections'], 'competitors');
        self::assertStringContainsString('Rival Bakery (website: https://rival.ca): Same street', $competitors);
        self::assertStringNotContainsString('Ignored', $competitors);

        $recs = explode("\n", self::body($r['sections'], 'recommendations'));
        self::assertStringContainsString('responsive', $recs[0]);
        self::assertStringContainsString('38/100', $recs[1]);
        self::assertStringContainsString('LocalBusiness', $recs[2]);

        $open = self::body($r['sections'], 'open_questions');
        self::assertStringContainsString('- Target customers', $open); // only an AI guess, so still to confirm
        self::assertStringNotContainsString('Phone', $open);
        self::assertStringNotContainsString('Social profiles', $open);
        self::assertStringNotContainsString('Official website', $open); // already on the client record
        self::assertSame('', self::body($r['sections'], 'notes'));
    }

    public function testFrenchAndEmptyData(): void
    {
        $r = ReportBuilder::build(['client' => ['display_name' => 'Vide', 'website_url' => null], 'facts' => []], 'fr');
        self::assertSame('Rapport de recherche : Vide', $r['title']);
        self::assertSame("À propos de l'entreprise", $r['sections'][0]['title']);
        self::assertStringContainsString("pas de site web connu", self::body($r['sections'], 'recommendations'));
        self::assertStringContainsString('- Profils sociaux', self::body($r['sections'], 'open_questions'));
        self::assertStringContainsString('- Site web officiel', self::body($r['sections'], 'open_questions'));
        self::assertStringContainsString('- Clientèle cible', self::body($r['sections'], 'open_questions'));
        self::assertSame([], $r['sources']);
    }

    public function testRefreshKeepsExistingSourceNumbers(): void
    {
        $existing = [['n' => 1, 'label' => 'Old source', 'url' => 'https://old.example/'], ['n' => 2, 'label' => 'Web page on example.ca', 'url' => 'https://example.ca/about']];
        $r = ReportBuilder::build(self::context(), 'en', ['summary'], $existing);
        self::assertCount(1, $r['sections']);
        self::assertStringContainsString('[2]', $r['sections'][0]['body']);
        self::assertSame('Old source', $r['sources'][0]['label']);
    }

    public function testTypedBracketNumbersAreNotCitations(): void
    {
        $context = self::context();
        $context['facts'] = [self::fact('business.description', 'We are [1] in town')];
        $r = ReportBuilder::build($context, 'en', ['summary']);
        self::assertStringContainsString('We are (1) in town [1]', $r['sections'][0]['body']);
    }

    public function testCitedSourcesLeaveOutUnusedOnes(): void
    {
        $sections = [['key' => 'a', 'body' => 'x [2] y [2]'], ['key' => 'b', 'body' => 'z [5]']];
        $sources = [['n' => 1, 'label' => 'one', 'url' => null], ['n' => 2, 'label' => 'two', 'url' => null], ['n' => 5, 'label' => 'five', 'url' => null]];
        self::assertSame(['two', 'five'], array_column(ReportService::citedSources($sections, $sources), 'label'));
    }

    public function testPageEscapesEverythingAndLinksOnlySafeUrls(): void
    {
        $report = [
            'title' => 'Report <script>alert(1)</script>',
            'language' => 'en',
            'version' => 3,
            'status' => 'final',
            'finalized_at' => '2026-12-19 12:00:00',
            'sections' => [
                ['key' => 'summary', 'title' => 'About', 'body' => "Hello <b>bold</b> [1] and [9]\n\n- see https://example.ca/page. and javascript:alert(1)\n- \"quoted\" <img src=x onerror=alert(1)>"],
                ['key' => 'notes', 'title' => 'Notes', 'body' => ''],
            ],
            'cited_sources' => [['n' => 1, 'label' => 'Site <i>', 'url' => 'https://example.ca/'], ['n' => 2, 'label' => 'Bad', 'url' => 'javascript:alert(1)']],
        ];
        $html = ReportPage::render($report, false, 'abc123');
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('href="javascript', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        self::assertStringContainsString('<sup><a href="#src-1">1</a></sup>', $html);
        self::assertStringContainsString('and [9]', $html); // not a known source: left as text
        self::assertStringContainsString('<a href="https://example.ca/page" rel="noopener noreferrer nofollow">https://example.ca/page</a>.', $html);
        self::assertStringContainsString('<ul><li>', $html);
        self::assertStringNotContainsString('<h2>Notes</h2>', $html); // empty sections are left out
        self::assertStringContainsString('<script nonce="abc123">', $html);
        self::assertStringNotContainsString('id="print"', $html); // no toolbar on shared links
        self::assertStringContainsString('Version 3 · 2026-12-19', $html);
        self::assertStringNotContainsString('Draft', $html);
    }
}
