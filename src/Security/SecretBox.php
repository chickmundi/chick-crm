<?php

declare(strict_types=1);

namespace ChickCRM\Security;

/**
 * Encrypts small secrets (2FA seeds) before they go into the database, with a key derived
 * from the site's secret salts in wp-config.php. A database dump alone does not reveal them.
 * If the salts are changed, stored secrets can no longer be read and users set up 2FA again.
 */
final class SecretBox
{
    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('Key must be 32 bytes.');
        }
    }

    public static function fromSalts(string $purpose): self
    {
        return new self(sodium_crypto_generichash(wp_salt('secure_auth') . '|ccrm|' . $purpose, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    public function seal(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function open(string $sealed): ?string
    {
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key
        );

        return $plain === false ? null : $plain;
    }
}
