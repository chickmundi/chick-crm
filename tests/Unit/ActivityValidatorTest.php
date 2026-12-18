<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Activities\ActivityValidator;
use PHPUnit\Framework\TestCase;

final class ActivityValidatorTest extends TestCase
{
    public function testNoteIsTheDefaultKind(): void
    {
        $result = (new ActivityValidator())->validate(['summary' => 'Called about the logo']);
        self::assertSame([], $result['errors']);
        self::assertSame('note', $result['data']['kind']);
    }

    public function testSummaryIsRequired(): void
    {
        self::assertArrayHasKey('summary', (new ActivityValidator())->validate(['kind' => 'call'])['errors']);
    }

    public function testEmailsCannotBeLoggedByHand(): void
    {
        $v = new ActivityValidator();
        self::assertArrayHasKey('kind', $v->validate(['kind' => 'email', 'summary' => 'Sent the quote'])['errors']);
        self::assertArrayHasKey('kind', $v->validate(['kind' => 'whatsapp', 'summary' => 'Sent the quote'])['errors']);
    }

    public function testOccurredAtIsConvertedToUtc(): void
    {
        $result = (new ActivityValidator())->validate([
            'kind' => 'meeting',
            'summary' => 'Kick-off',
            'occurred_at' => '2026-12-17T10:00:00-05:00',
        ]);
        self::assertSame('2026-12-17 15:00:00', $result['data']['occurred_at']);
    }
}
