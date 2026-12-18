<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Deals\DealValidator;
use PHPUnit\Framework\TestCase;

final class DealValidatorTest extends TestCase
{
    private const CLIENT = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    public function testCreateNeedsTitleAndClient(): void
    {
        $errors = (new DealValidator())->validate([], true)['errors'];
        self::assertArrayHasKey('title', $errors);
        self::assertArrayHasKey('client_id', $errors);
    }

    public function testValueIsStoredInMinorUnitsPerCurrency(): void
    {
        $v = new DealValidator();
        $cad = $v->validate(['title' => 'Website', 'client_id' => self::CLIENT, 'value' => '4,500.50', 'currency' => 'CAD'], true);
        self::assertSame([], $cad['errors']);
        self::assertSame(450050, $cad['data']['value_minor']);

        $xaf = $v->validate(['title' => 'Site', 'client_id' => self::CLIENT, 'value' => '1500000', 'currency' => 'XAF'], true);
        self::assertSame(1500000, $xaf['data']['value_minor']);

        $bad = $v->validate(['title' => 'Site', 'client_id' => self::CLIENT, 'value' => '10.5', 'currency' => 'XAF'], true);
        self::assertArrayHasKey('value', $bad['errors']);
    }

    public function testValueNeedsACurrencyAndCannotBeNegative(): void
    {
        $v = new DealValidator();
        self::assertArrayHasKey('currency', $v->validate(['value' => '100'], false)['errors']);
        self::assertArrayHasKey('value', $v->validate(['value' => '-5', 'currency' => 'USD'], false)['errors']);
        self::assertNull($v->validate(['value' => '', 'currency' => 'USD'], false)['data']['value_minor']);
    }

    public function testProbabilityAndCloseDate(): void
    {
        $v = new DealValidator();
        $errors = $v->validate(['probability' => 150, 'expected_close' => '31/01/2027'], false)['errors'];
        self::assertArrayHasKey('probability', $errors);
        self::assertArrayHasKey('expected_close', $errors);
    }

    public function testUpdateCannotBlankTheTitle(): void
    {
        self::assertArrayHasKey('title', (new DealValidator())->validate(['title' => ' '], false)['errors']);
    }
}
