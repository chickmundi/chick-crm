<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Clients\ClientValidator;
use PHPUnit\Framework\TestCase;

final class ClientValidatorTest extends TestCase
{
    private ClientValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ClientValidator();
    }

    public function testCreateNeedsOnlyABusinessName(): void
    {
        $result = $this->validator->validate(['display_name' => '  ABC Construction '], true);
        self::assertSame([], $result['errors']);
        self::assertSame('ABC Construction', $result['data']['display_name']);
    }

    public function testCreateWithoutNameFails(): void
    {
        $result = $this->validator->validate(['city' => 'Montreal'], true);
        self::assertArrayHasKey('display_name', $result['errors']);
    }

    public function testUpdateCannotBlankTheName(): void
    {
        $result = $this->validator->validate(['display_name' => '   '], false);
        self::assertArrayHasKey('display_name', $result['errors']);
    }

    public function testNormalisesWebsiteEmailCountryAndCurrency(): void
    {
        $result = $this->validator->validate([
            'display_name' => 'ABC',
            'website_url' => 'abcconstruction.ca',
            'email' => 'Info@ABC.ca',
            'country' => 'ca',
            'default_currency' => 'usd',
        ], true);

        self::assertSame([], $result['errors']);
        self::assertSame('https://abcconstruction.ca', $result['data']['website_url']);
        self::assertSame('info@abc.ca', $result['data']['email']);
        self::assertSame('CA', $result['data']['country']);
        self::assertSame('USD', $result['data']['default_currency']);
    }

    public function testRejectsBadValues(): void
    {
        $result = $this->validator->validate([
            'display_name' => 'ABC',
            'email' => 'not-an-email',
            'country' => 'Canada',
            'lifecycle_stage' => 'hot',
            'default_currency' => 'EUR',
            'account_manager_id' => 'abc',
        ], true);

        foreach (['email', 'country', 'lifecycle_stage', 'default_currency', 'account_manager_id'] as $field) {
            self::assertArrayHasKey($field, $result['errors'], $field);
        }
    }

    public function testStripsMarkup(): void
    {
        $result = $this->validator->validate(['display_name' => '<script>alert(1)</script>ABC'], true);
        self::assertSame('alert(1)ABC', $result['data']['display_name']);
    }

    public function testEnforcesLengthLimits(): void
    {
        $result = $this->validator->validate(['display_name' => str_repeat('a', 201)], true);
        self::assertArrayHasKey('display_name', $result['errors']);
    }
}
