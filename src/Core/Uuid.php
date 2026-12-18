<?php

declare(strict_types=1);

namespace ChickCRM\Core;

use InvalidArgumentException;

/**
 * UUIDv7 ids: time-ordered (good for InnoDB indexes), stored as BINARY(16),
 * exposed as canonical lowercase strings in the API.
 */
final class Uuid
{
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /** Returns 16 raw bytes. */
    public static function v7Bytes(?int $unixMs = null): string
    {
        $ms = $unixMs ?? (int) floor(microtime(true) * 1000);
        $time = substr(pack('J', $ms), 2, 6); // 48-bit big-endian timestamp
        $rand = random_bytes(10);

        $bytes = $time . $rand;
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x70); // version 7
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80); // RFC 4122 variant

        return $bytes;
    }

    public static function v7(?int $unixMs = null): string
    {
        return self::toString(self::v7Bytes($unixMs));
    }

    public static function toString(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            throw new InvalidArgumentException('A UUID must be 16 bytes.');
        }
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    public static function toBytes(string $uuid): string
    {
        $uuid = strtolower($uuid);
        if (!self::isValid($uuid)) {
            throw new InvalidArgumentException('Invalid UUID.');
        }

        return (string) hex2bin(str_replace('-', '', $uuid));
    }

    public static function isValid(string $uuid): bool
    {
        return preg_match(self::PATTERN, strtolower($uuid)) === 1;
    }
}
