<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Contacts\ContactValidator;
use PHPUnit\Framework\TestCase;

final class ContactValidatorTest extends TestCase
{
    public function testNeedsANameOrEmail(): void
    {
        $v = new ContactValidator();
        self::assertArrayHasKey('first_name', $v->validate(['phone' => '514-555-0100'], true)['errors']);
        self::assertSame([], $v->validate(['email' => 'Marie@Example.ca'], true)['errors']);
        self::assertSame([], $v->validate(['last_name' => 'Tremblay'], true)['errors']);
    }

    public function testEmailIsLowercased(): void
    {
        $result = (new ContactValidator())->validate(['email' => 'Marie@Example.CA'], true);
        self::assertSame('marie@example.ca', $result['data']['email']);
    }

    public function testEmailConsentNeedsASource(): void
    {
        $v = new ContactValidator();
        $missing = $v->validate(['first_name' => 'Marie', 'consent_email' => true], true);
        self::assertArrayHasKey('consent_source', $missing['errors']);

        $ok = $v->validate(['first_name' => 'Marie', 'consent_email' => 'true', 'consent_source' => 'Signed the quote form'], true);
        self::assertSame([], $ok['errors']);
        self::assertSame(1, $ok['data']['consent_email']);

        $withdrawn = $v->validate(['consent_email' => false, 'consent_source' => 'ignored'], false);
        self::assertSame(0, $withdrawn['data']['consent_email']);
        self::assertNull($withdrawn['data']['consent_source']);
    }

    public function testLinkValidation(): void
    {
        $v = new ContactValidator();
        self::assertSame(['role' => 'Owner', 'is_primary' => 1], $v->validateLink(['role' => 'Owner', 'is_primary' => true])['data']);
        self::assertArrayHasKey('is_primary', $v->validateLink(['is_primary' => 'maybe'])['errors']);
    }
}
