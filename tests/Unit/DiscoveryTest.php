<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Discovery\FormPage;
use ChickCRM\Discovery\Questions;
use ChickCRM\Research\FactFields;
use ChickCRM\Research\ResearchImport;
use PHPUnit\Framework\TestCase;

final class DiscoveryTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function fact(string $key, string $value, string $status, ?string $url = 'https://example.ca/'): array
    {
        return ['field_key' => $key, 'value' => $value, 'status' => $status, 'source_url' => $url, 'superseded_by' => null];
    }

    public function testAsksOnlyWhatIsNotKnown(): void
    {
        $client = ['phone' => '+1 819 555 0100', 'email' => '', 'website_url' => null];
        $facts = [
            self::fact('business.description', 'Bakery', 'verified'),
            self::fact('social.facebook', 'https://facebook.com/x', 'verified'),
            self::fact('business.services', 'Bread', 'unverified'),
            self::fact('business.services', 'Cakes', 'unverified'),
            self::fact('business.audience', 'AI guess', 'ai_assumption', null),
            array_merge(self::fact('business.hours', 'Old', 'verified'), ['superseded_by' => 'x']),
        ];
        $open = array_column(Questions::pick($client, $facts), 'suggestion', 'key');
        self::assertArrayNotHasKey('business.description', $open); // verified
        self::assertArrayNotHasKey('contact.phone', $open);        // on the client record
        self::assertArrayNotHasKey(Questions::SOCIAL, $open);      // a profile is verified
        self::assertArrayHasKey('contact.email', $open);
        self::assertArrayHasKey('business.hours', $open);          // only a superseded answer
        self::assertSame("Bread\nCakes", $open['business.services']); // found online, offered to confirm
        self::assertNull($open['business.audience']);              // AI guesses are never suggested
        self::assertArrayHasKey('project.goals', $open);
        self::assertSame('business.description', Questions::keys()[0]);
    }

    public function testAnswersBecomeNormalizedFacts(): void
    {
        [$v, $e] = Questions::answer('business.services', "Bread\n\n  Cakes \n", '', 'fr');
        self::assertNull($e);
        self::assertSame(['business.services' => ['Bread', 'Cakes']], $v);

        [$v, $e] = Questions::answer(Questions::SOCIAL, "instagram.com/abc\nhttps://www.facebook.com/abc", '', 'fr');
        self::assertNull($e);
        self::assertSame(['social.instagram' => ['https://instagram.com/abc'], 'social.facebook' => ['https://www.facebook.com/abc']], $v);

        [, $e] = Questions::answer(Questions::SOCIAL, 'https://example.com/me', '', 'fr');
        self::assertStringContainsString('réseau social', (string) $e);

        [$v, $e] = Questions::answer('website.url', 'monsite.ca', '', 'fr');
        self::assertSame(['website.url' => ['https://monsite.ca']], $v);

        [, $e] = Questions::answer('contact.email', 'not-an-email', '', 'fr');
        self::assertSame('Ce n’est pas une adresse courriel valide.', $e);
        [, $e] = Questions::answer('contact.email', 'not-an-email', '', 'en');
        self::assertSame('Not an email address.', $e);

        [$v] = Questions::answer('project.features', ['Online booking', 'Hacked option', 'Blog or news'], 'Gift cards', 'en');
        self::assertSame(['project.features' => ['Online booking', 'Blog or news', 'Gift cards']], $v);
        [$v] = Questions::answer('project.languages', 'Français et anglais', '', 'fr');
        self::assertSame(['project.languages' => ['Français et anglais']], $v);
        [$v] = Questions::answer('contact.phone', '   ', '', 'fr');
        self::assertSame([], $v);
        [, $e] = Questions::answer('project.pages', implode("\n", range(1, 25)), '', 'en');
        self::assertSame('20 lines at most.', $e);
    }

    public function testProjectFieldsAreNeverTakenFromWebResearch(): void
    {
        self::assertTrue(FactFields::exists('project.budget'));
        self::assertFalse(FactFields::researchable('project.budget'));
        self::assertTrue(FactFields::researchable('contact.phone'));
        $parsed = ResearchImport::parse((string) json_encode(['facts' => [
            ['field' => 'project.budget', 'value' => '10000', 'source_url' => 'https://example.ca/', 'evidence' => 'x', 'inferred' => false],
            ['field' => 'contact.phone', 'value' => '+1 819 555 0100', 'source_url' => 'https://example.ca/', 'evidence' => 'x', 'inferred' => false],
        ]]));
        self::assertSame(['contact.phone'], array_column($parsed['facts'], 'field_key'));
        self::assertStringContainsString('project.budget', implode(' ', $parsed['skipped']));
    }

    public function testFormEscapesAndKeepsAnswersAfterAnError(): void
    {
        $form = ['language' => 'fr', 'questions' => [
            ['key' => 'contact.email', 'suggestion' => null],
            ['key' => 'business.services', 'suggestion' => "Pain\n<script>x</script>"],
            ['key' => 'project.features', 'suggestion' => null],
            ['key' => 'bogus.key', 'suggestion' => null],
        ]];
        $html = FormPage::render($form, 'Boulangerie <b>', null, []);
        self::assertStringContainsString('Boulangerie &lt;b&gt;', $html);
        self::assertStringContainsString('Pain' . "\n" . '&lt;script&gt;x&lt;/script&gt;</textarea>', $html);
        self::assertStringContainsString('Nous avons trouvé ceci en ligne', $html);
        self::assertStringContainsString('name="q[project.features][]" value="Réservation en ligne"', $html);
        self::assertStringNotContainsString('bogus', $html);
        self::assertStringContainsString('name="website_check"', $html);

        $html = FormPage::render($form, 'X', ['q' => ['contact.email' => 'bad"><x', 'project.features' => ['Blogue ou nouvelles']]], ['contact.email' => 'Ce n’est pas une adresse courriel valide.']);
        self::assertStringContainsString('value="bad&quot;&gt;&lt;x"', $html);
        self::assertStringContainsString('value="Blogue ou nouvelles" checked', $html);
        self::assertStringContainsString('class="q has-error"', $html);
        self::assertStringNotContainsString('Nous avons trouvé ceci en ligne', $html);
    }
}
