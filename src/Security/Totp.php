<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * Time-based one-time passwords (RFC 6238, SHA-1, 6 digits, 30 seconds), the format every
 * authenticator app (Google Authenticator, 1Password, Authy, Microsoft Authenticator) reads.
 * Pure PHP so it can be unit-tested against the RFC test vectors.
 */
final class Totp
{
    public const PERIOD = 30;
    public const DIGITS = 6;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** A new 160-bit secret, base32-encoded as authenticator apps expect. */
    public static function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function step(int $unixTime): int
    {
        return intdiv($unixTime, self::PERIOD);
    }

    /** The code for one time step. $secret is base32. */
    public static function code(string $secret, int $step, int $digits = self::DIGITS): string
    {
        $hash = hash_hmac('sha1', pack('J', $step), self::base32Decode($secret), true);
        $offset = ord($hash[19]) & 0x0f;
        $binary = ((ord($hash[$offset]) & 0x7f) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);

        return str_pad((string) ($binary % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Checks a code against the current step and one step either side (clock drift).
     * A step at or before $lastUsedStep is refused, so a code can't be replayed.
     *
     * @return int|null The step that matched, to store as the new last used step.
     */
    public static function verify(string $secret, string $code, int $unixTime, int $lastUsedStep = -1, int $window = 1): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{' . self::DIGITS . '}$/', $code) !== 1) {
            return null;
        }
        $now = self::step($unixTime);
        $matched = null;
        for ($i = -$window; $i <= $window; $i++) {
            $step = $now + $i;
            // Compare every candidate so timing does not reveal which one matched.
            if (hash_equals(self::code($secret, $step), $code) && $step > $lastUsedStep) {
                $matched = $step;
            }
        }

        return $matched;
    }

    /** otpauth:// link for the QR code an authenticator app scans. */
    public static function provisioningUri(string $secret, string $account, string $issuer): string
    {
        return sprintf(
            'otpauth://totp/%s:%s?secret=%s&issuer=%s&algorithm=SHA1&digits=%d&period=%d',
            rawurlencode($issuer),
            rawurlencode($account),
            $secret,
            rawurlencode($issuer),
            self::DIGITS,
            self::PERIOD
        );
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $char) {
            $bits .= str_pad(decbin(ord($char)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }

        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $text = strtoupper(preg_replace('/[\s=-]+/', '', $text) ?? '');
        $bits = '';
        foreach (str_split($text) as $char) {
            $value = strpos(self::ALPHABET, $char);
            if ($value === false) {
                throw new \InvalidArgumentException('The secret is not valid base32.');
            }
            $bits .= str_pad(decbin($value), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr((int) bindec($byte));
            }
        }

        return $out;
    }
}
