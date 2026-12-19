<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Prompts\PromptBuilder;
use PHPUnit\Framework\TestCase;

final class PromptBuilderTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fact(string $key, string $value, string $status = 'verified'): array
    {
        return ['field_key' => $key, 'value' => $value, 'status' => $status, 'superseded_by' => null];
    }

    /** @return array<string, mixed> */
    private static function context(array $extraFacts = []): array
    {
        return [
            'client' => ['id' => 'c', 'display_name' => 'Boulangerie du Roy', 'website_url' => 'https://old.example', 'phone' => '+1 819 555 0100', 'email' => ''],
            'facts' => array_merge([
                self::fact('business.description', 'Artisan bakery'),
                self::fact('business.services', 'Bread'),
                self::fact('business.services', 'Cakes'),
                self::fact('location.city', 'Trois-Rivières'),
                self::fact('location.region', 'QC'),
                self::fact('project.features', 'Réservation en ligne'),
                self::fact('project.features', 'Gift cards'),
                self::fact('project.languages', 'Français et anglais'),
                self::fact('social.instagram', 'https://instagram.com/roy'),
                self::fact('reviews.summary', 'Made-up praise', 'ai_assumption'),
            ], $extraFacts),
            'checks' => ['created_at' => '2026-12-19 10:00:00', 'findings' => [
                'findings' => [['level' => 'problem', 'title' => 'The site does not use HTTPS', 'detail' => ''], ['level' => 'good', 'title' => 'Titles ok', 'detail' => '']],
                'pages' => [['url' => 'https://old.example/', 'status' => 200], ['url' => 'https://old.example/gone', 'status' => 404]],
            ]],
            'speed' => ['performance' => 41],
            'competitors' => [['name' => 'Rival', 'website_url' => 'https://rival.example', 'status' => 'accepted'], ['name' => 'Nope', 'status' => 'suggested']],
        ];
    }

    /** @param list<array<string, mixed>> $sections */
    private static function body(array $sections, string $key): string
    {
        return (string) array_column($sections, 'body', 'key')[$key];
    }

    public function testBuildsEverySectionFromVerifiedDataOnly(): void
    {
        $s = PromptBuilder::build(self::context());
        self::assertSame(PromptBuilder::SECTION_KEYS, array_column($s, 'key'));
        $all = implode("\n", array_column($s, 'body'));
        self::assertStringNotContainsString('Made-up praise', $all);
        self::assertStringContainsString('- Business: Boulangerie du Roy', self::body($s, 'brief'));
        self::assertStringContainsString('Main goal of the website: [NOT CONFIRMED', self::body($s, 'brief'));
        self::assertStringContainsString('Français et anglais (French first)', self::body($s, 'brief'));
        self::assertStringContainsString("- Bread\n- Cakes", self::body($s, 'pages'));
        self::assertStringContainsString('https://old.example/', self::body($s, 'pages'));
        self::assertStringNotContainsString('/gone', self::body($s, 'pages'));
        self::assertStringContainsString('Rival (https://rival.example)', self::body($s, 'design'));
        self::assertStringNotContainsString('Nope', self::body($s, 'design'));
        self::assertStringContainsString('- Phone: +1 819 555 0100', self::body($s, 'content')); // from the client record
        self::assertStringContainsString('- Email: [NOT CONFIRMED]', self::body($s, 'content'));
        self::assertStringContainsString('https://instagram.com/roy', self::body($s, 'content'));
        $features = self::body($s, 'features');
        self::assertStringContainsString('Online booking', $features);
        self::assertStringContainsString('Gift cards (requested by the client', $features);
        self::assertStringContainsString('Polylang', $features);
        self::assertStringContainsString('The site does not use HTTPS', self::body($s, 'seo'));
        self::assertStringNotContainsString('Titles ok', self::body($s, 'seo'));
        self::assertStringContainsString('the current site scores 41', self::body($s, 'technical'));
        self::assertStringContainsString('Law 25', self::body($s, 'technical'));
        self::assertStringContainsString('Never invent testimonials', self::body($s, 'rules'));
        $open = self::body($s, 'open_questions');
        self::assertStringContainsString('- Email', $open);
        self::assertStringContainsString('- Goals for the new website', $open);
        self::assertStringNotContainsString('- Phone', $open);
    }

    public function testOnlySectionsWhoseDataChangedGetANewHash(): void
    {
        $before = array_column(PromptBuilder::build(self::context()), 'input_hash', 'key');
        $after = array_column(PromptBuilder::build(self::context([self::fact('brand.colors', 'Navy and gold')])), 'input_hash', 'key');
        $changed = array_keys(array_diff_assoc($after, $before));
        sort($changed);
        self::assertSame(['design', 'open_questions'], $changed);
        // An unverified fact changes nothing.
        $same = array_column(PromptBuilder::build(self::context([self::fact('brand.colors', 'Red', 'unverified')])), 'input_hash', 'key');
        self::assertSame($before, $same);
    }

    public function testAssembleAndPartialBuild(): void
    {
        $s = PromptBuilder::build(self::context(), ['rules']);
        self::assertCount(1, $s);
        $text = PromptBuilder::assemble('Boulangerie du Roy', [['title' => 'Rules', 'body' => 'x'], ['title' => 'Empty', 'body' => '  ']]);
        self::assertStringStartsWith('You are an expert WordPress developer. Build a complete, production-ready WordPress website for "Boulangerie du Roy"', $text);
        self::assertStringContainsString("## Rules\n\nx", $text);
        self::assertStringNotContainsString('## Empty', $text);
    }
}
