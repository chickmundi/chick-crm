<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * Encrypts small secrets (2FA seeds) before they go into the database, with AES-256-GCM and a key
 * derived from the site's secret salts in wp-config.php. A database dump alone does not reveal them.
 * OpenSSL is used rather than libsodium because the host's command-line PHP has no sodium extension.
 * If the salts are changed, stored secrets can no longer be read and users set up 2FA again.
 */
final class SecretBox
{
    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'g1:';
    private const IV_BYTES = 12;
    private const TAG_BYTES = 16;

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('Key must be 32 bytes.');
        }
    }

    public static function fromSalts(string $purpose): self
    {
        return new self(hash_hmac('sha256', 'ccrm|' . $purpose, wp_salt('secure_auth'), true));
    }

    public function seal(string $plain): string
    {
        $iv = random_bytes(self::IV_BYTES);
        $tag = '';
        $cipher = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_BYTES);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    public function open(string $sealed): ?string
    {
        if (!str_starts_with($sealed, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($sealed, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) <= self::IV_BYTES + self::TAG_BYTES) {
            return null;
        }
        $plain = openssl_decrypt(
            substr($raw, self::IV_BYTES + self::TAG_BYTES),
            self::CIPHER,
            $this->key,
            OPENSSL_RAW_DATA,
            substr($raw, 0, self::IV_BYTES),
            substr($raw, self::IV_BYTES, self::TAG_BYTES)
        );

        return $plain === false ? null : $plain;
    }
}
