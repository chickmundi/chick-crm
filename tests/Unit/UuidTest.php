<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Core\Uuid;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    public function testV7HasVersionAndVariantBits(): void
    {
        $uuid = Uuid::v7();
        self::assertTrue(Uuid::isValid($uuid));
        self::assertSame('7', $uuid[14]);
        self::assertContains($uuid[19], ['8', '9', 'a', 'b']);
    }

    public function testRoundTripThroughBytes(): void
    {
        $uuid = Uuid::v7();
        $bytes = Uuid::toBytes($uuid);
        self::assertSame(16, strlen($bytes));
        self::assertSame($uuid, Uuid::toString($bytes));
    }

    public function testIdsAreTimeOrdered(): void
    {
        $earlier = Uuid::v7(1_700_000_000_000);
        $later = Uuid::v7(1_700_000_000_001);
        self::assertLessThan(0, strcmp($earlier, $later));
    }

    public function testRejectsInvalid(): void
    {
        self::assertFalse(Uuid::isValid('not-a-uuid'));
        $this->expectException(InvalidArgumentException::class);
        Uuid::toBytes("1' OR '1'='1");
    }
}
