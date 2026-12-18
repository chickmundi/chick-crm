<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Core\Input;
use PHPUnit\Framework\TestCase;

final class InputTest extends TestCase
{
    public function testAbsentFieldsAreLeftAlone(): void
    {
        $data = [];
        $errors = [];
        Input::string([], 'name', 10, $data, $errors);
        Input::date([], 'due', $data, $errors);
        self::assertSame([], $data);
        self::assertSame([], $errors);
    }

    public function testStringStripsTagsAndLimitsLength(): void
    {
        $data = [];
        $errors = [];
        Input::string(['a' => ' <b>Hi</b> ', 'b' => str_repeat('x', 11), 'c' => ''], 'a', 10, $data, $errors);
        Input::string(['b' => str_repeat('x', 11)], 'b', 10, $data, $errors);
        Input::string(['c' => '   '], 'c', 10, $data, $errors);
        self::assertSame('Hi', $data['a']);
        self::assertArrayHasKey('b', $errors);
        self::assertNull($data['c']);
    }

    public function testDateMustBeARealCalendarDate(): void
    {
        $data = [];
        $errors = [];
        Input::date(['d' => '2027-02-30'], 'd', $data, $errors);
        Input::date(['ok' => '2027-02-28'], 'ok', $data, $errors);
        self::assertArrayHasKey('d', $errors);
        self::assertSame('2027-02-28', $data['ok']);
    }

    public function testDateTimeIsStoredInUtc(): void
    {
        $data = [];
        $errors = [];
        Input::dateTime(['t' => '2027-01-31T09:30:00-05:00'], 't', $data, $errors);
        Input::dateTime(['bad' => 'next tuesday'], 'bad', $data, $errors);
        self::assertSame('2027-01-31 14:30:00', $data['t']);
        self::assertArrayHasKey('bad', $errors);
    }

    public function testIntegerRangeAndFormat(): void
    {
        $data = [];
        $errors = [];
        Input::integer(['p' => '40'], 'p', 0, 100, $data, $errors);
        Input::integer(['high' => 101], 'high', 0, 100, $data, $errors);
        Input::integer(['frac' => '4.5'], 'frac', 0, 100, $data, $errors);
        Input::integer(['empty' => ''], 'empty', 0, 100, $data, $errors);
        self::assertSame(40, $data['p']);
        self::assertArrayHasKey('high', $errors);
        self::assertArrayHasKey('frac', $errors);
        self::assertNull($data['empty']);
    }

    public function testUuidAndChoice(): void
    {
        $data = [];
        $errors = [];
        Input::uuid(['id' => '0190A1B2-C3D4-7E5F-8A9B-0C1D2E3F4A5B'], 'id', $data, $errors);
        Input::uuid(['bad' => '123'], 'bad', $data, $errors);
        Input::choice(['k' => 'call'], 'k', ['note', 'call'], $data, $errors);
        Input::choice(['x' => 'email'], 'x', ['note', 'call'], $data, $errors);
        self::assertSame('0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', $data['id']);
        self::assertArrayHasKey('bad', $errors);
        self::assertSame('call', $data['k']);
        self::assertArrayHasKey('x', $errors);
    }
}
