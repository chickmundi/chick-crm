<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Security\BackupCodes;
use ChickCRM\Security\HostGuard;
use ChickCRM\Security\SecretBox;
use ChickCRM\Security\Totp;
use PHPUnit\Framework\TestCase;

final class TwoFactorRulesTest extends TestCase
{
    /** RFC 6238 appendix B, SHA-1 secret "12345678901234567890". */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    public function testRfc6238Vectors(): void
    {
        $vectors = [59 => '94287082', 1111111109 => '07081804', 1111111111 => '14050471', 1234567890 => '89005924', 2000000000 => '69279037', 20000000000 => '65353130'];
        foreach ($vectors as $time => $code) {
            self::assertSame($code, Totp::code(self::RFC_SECRET, Totp::step($time), 8), (string) $time);
        }
    }

    public function testBase32RoundTrip(): void
    {
        self::assertSame(self::RFC_SECRET, Totp::base32Encode('12345678901234567890'));
        $bytes = random_bytes(20);
        self::assertSame($bytes, Totp::base32Decode(Totp::base32Encode($bytes)));
        self::assertSame(32, strlen(Totp::generateSecret()));
    }

    public function testVerifyAllowsOneStepDriftAndRefusesReplay(): void
    {
        $secret = Totp::generateSecret();
        $now = 1_800_000_000;
        $step = Totp::step($now);
        self::assertSame($step, Totp::verify($secret, Totp::code($secret, $step), $now));
        self::assertSame($step - 1, Totp::verify($secret, Totp::code($secret, $step - 1), $now));
        self::assertSame($step + 1, Totp::verify($secret, Totp::code($secret, $step + 1), $now));
        self::assertNull(Totp::verify($secret, Totp::code($secret, $step - 2), $now));
        self::assertNull(Totp::verify($secret, Totp::code($secret, $step), $now, $step), 'replayed code');
        self::assertNull(Totp::verify($secret, '12345', $now));
        self::assertNull(Totp::verify($secret, 'abcdef', $now));
        $spaced = substr(Totp::code($secret, $step), 0, 3) . ' ' . substr(Totp::code($secret, $step), 3);
        self::assertSame($step, Totp::verify($secret, $spaced, $now));
    }

    public function testProvisioningUri(): void
    {
        $uri = Totp::provisioningUri('ABC', 'david@example.com', 'Chick CRM');
        self::assertSame('otpauth://totp/Chick%20CRM:david%40example.com?secret=ABC&issuer=Chick%20CRM&algorithm=SHA1&digits=6&period=30', $uri);
    }

    public function testBackupCodesAreOneUseHashes(): void
    {
        $codes = BackupCodes::generate();
        self::assertCount(10, $codes);
        self::assertCount(10, array_unique($codes));
        self::assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $codes[0]);
        $hashes = BackupCodes::hashAll($codes);
        self::assertNotContains($codes[3], $hashes);
        self::assertSame(3, BackupCodes::match(strtoupper(str_replace('-', ' ', $codes[3])), $hashes));
        self::assertNull(BackupCodes::match('aaaaa-aaaaa', $hashes));
        self::assertNull(BackupCodes::match('short', $hashes));
    }

    public function testSecretBoxRoundTripAndTamper(): void
    {
        $box = new SecretBox(str_repeat('k', 32));
        $sealed = $box->seal('JBSWY3DPEHPK3PXP');
        self::assertNotSame($sealed, $box->seal('JBSWY3DPEHPK3PXP'), 'random nonce');
        self::assertSame('JBSWY3DPEHPK3PXP', $box->open($sealed));
        self::assertNull((new SecretBox(str_repeat('x', 32)))->open($sealed));
        self::assertNull($box->open('not base64!'));
    }

    public function testHostGuard(): void
    {
        self::assertTrue(HostGuard::allowed('crm.chickservice.com', 'crm.chickservice.com'));
        self::assertTrue(HostGuard::allowed('CRM.ChickService.com:443', 'crm.chickservice.com'));
        self::assertTrue(HostGuard::allowed('crm.chickservice.com.', 'crm.chickservice.com'));
        self::assertFalse(HostGuard::allowed('chickservice.com', 'crm.chickservice.com'));
        self::assertFalse(HostGuard::allowed('www.chickservice.com', 'crm.chickservice.com'));
        self::assertFalse(HostGuard::allowed('evil-crm.chickservice.com', 'crm.chickservice.com'));
        self::assertTrue(HostGuard::allowed('staging.example.test', 'crm.chickservice.com', ['staging.example.test']));
        self::assertTrue(HostGuard::allowed('', 'crm.chickservice.com'), 'no host header (CLI)');
    }
}
