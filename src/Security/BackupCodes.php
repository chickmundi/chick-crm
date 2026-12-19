<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * One-use recovery codes for when the phone with the authenticator app is lost.
 * Only hashes are stored; the plain codes are shown once.
 */
final class BackupCodes
{
    public const COUNT = 10;
    // No 0/O, 1/I/L, so codes can be read off paper without mistakes.
    private const ALPHABET = 'abcdefghjkmnpqrstuvwxyz23456789';

    /** @return list<string> e.g. "k7p2m-x9qra" */
    public static function generate(int $count = self::COUNT): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $codes[] = substr($raw, 0, 5) . '-' . substr($raw, 5);
        }

        return $codes;
    }

    public static function normalize(string $code): string
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code) ?? '');
    }

    /**
     * @param list<string> $codes
     * @return list<string>
     */
    public static function hashAll(array $codes): array
    {
        return array_map(static fn (string $c): string => password_hash(self::normalize($c), PASSWORD_DEFAULT), $codes);
    }

    /**
     * @param list<string> $hashes
     * @return int|null Index of the matching hash, so the caller can remove it.
     */
    public static function match(string $code, array $hashes): ?int
    {
        $code = self::normalize($code);
        if (strlen($code) !== 10) {
            return null;
        }
        foreach ($hashes as $i => $hash) {
            if (password_verify($code, $hash)) {
                return $i;
            }
        }

        return null;
    }
}
