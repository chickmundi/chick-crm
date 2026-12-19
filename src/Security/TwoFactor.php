<?php

declare(strict_types=1);

namespace ChickCRM\Security;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\ValidationException;

/**
 * Two-step login for CRM users: an authenticator-app code after the password, with backup codes.
 * State lives in user meta; the TOTP secret is encrypted. Every change is audited (never the secret).
 *
 * Recovery when someone loses both phone and backup codes: an administrator runs
 *   wp user meta delete <user> ccrm_2fa_secret
 * on the server, which turns two-step login off for that user.
 */
final class TwoFactor
{
    public const META_SECRET = 'ccrm_2fa_secret';
    public const META_PENDING = 'ccrm_2fa_pending';
    public const META_LAST_STEP = 'ccrm_2fa_last_step';
    public const META_BACKUP = 'ccrm_2fa_backup';
    public const META_LOGIN = 'ccrm_2fa_login';
    public const OPTION_REQUIRED = 'ccrm_2fa_required';
    private const ISSUER = 'Chick CRM';
    private const LOGIN_TTL = 600;
    private const MAX_ATTEMPTS = 5;
    private const PENDING_TTL = 1800;

    public function __construct(private ?SecretBox $secretBox = null)
    {
    }

    private function box(): SecretBox
    {
        return $this->secretBox ??= SecretBox::fromSalts('2fa');
    }

    public function isEnabled(int $userId): bool
    {
        return $this->secret($userId) !== null;
    }

    /** Whether the site requires two-step login for this user (set by the owner). */
    public function isRequired(int $userId): bool
    {
        return (bool) get_option(self::OPTION_REQUIRED, false) && user_can($userId, 'ccrm_access');
    }

    /** @return array{enabled: bool, required: bool, backup_codes_left: int} */
    public function status(int $userId): array
    {
        return [
            'enabled' => $this->isEnabled($userId),
            'required' => $this->isRequired($userId),
            'backup_codes_left' => count($this->backupHashes($userId)),
        ];
    }

    /**
     * Starts setup: a new secret, kept pending until a code from the app confirms it.
     *
     * @return array{secret: string, uri: string}
     */
    public function beginSetup(int $userId): array
    {
        if ($this->isEnabled($userId)) {
            throw new ValidationException(['code' => 'Two-step login is already on. Turn it off first to move to a new phone.']);
        }
        $secret = Totp::generateSecret();
        update_user_meta($userId, self::META_PENDING, ['secret' => $this->box()->seal($secret), 'created' => time()]);
        $user = get_userdata($userId);
        $account = $user !== false ? (string) $user->user_email : 'user-' . $userId;

        return ['secret' => $secret, 'uri' => Totp::provisioningUri($secret, $account, self::ISSUER)];
    }

    /**
     * Confirms setup with a code from the app and returns the backup codes (shown once).
     *
     * @return list<string>
     */
    public function confirmSetup(int $userId, string $code): array
    {
        $pending = get_user_meta($userId, self::META_PENDING, true);
        $secret = is_array($pending) && is_string($pending['secret'] ?? null) && (int) ($pending['created'] ?? 0) > time() - self::PENDING_TTL
            ? $this->box()->open($pending['secret']) : null;
        if ($secret === null) {
            throw new ValidationException(['code' => 'Setup expired. Start again.']);
        }
        $step = Totp::verify($secret, $code, time());
        if ($step === null) {
            throw new ValidationException(['code' => 'That code is not right. Check the time on your phone and try the newest code.']);
        }
        update_user_meta($userId, self::META_SECRET, $this->box()->seal($secret));
        update_user_meta($userId, self::META_LAST_STEP, $step);
        delete_user_meta($userId, self::META_PENDING);
        $codes = BackupCodes::generate();
        update_user_meta($userId, self::META_BACKUP, BackupCodes::hashAll($codes));
        AuditLog::record('2fa_enabled', 'users', null, null, ['user_id' => $userId]);

        return $codes;
    }

    public function disable(int $userId, string $code): void
    {
        if (!$this->verifyCode($userId, $code)) {
            throw new ValidationException(['code' => 'That code is not right.']);
        }
        foreach ([self::META_SECRET, self::META_LAST_STEP, self::META_BACKUP, self::META_LOGIN, self::META_PENDING] as $key) {
            delete_user_meta($userId, $key);
        }
        AuditLog::record('2fa_disabled', 'users', null, null, ['user_id' => $userId]);
    }

    /** @return list<string> */
    public function regenerateBackupCodes(int $userId, string $code): array
    {
        if (!$this->verifyCode($userId, $code, false)) {
            throw new ValidationException(['code' => 'Enter a current code from your authenticator app.']);
        }
        $codes = BackupCodes::generate();
        update_user_meta($userId, self::META_BACKUP, BackupCodes::hashAll($codes));
        AuditLog::record('2fa_backup_codes_regenerated', 'users', null, null, ['user_id' => $userId]);

        return $codes;
    }

    /** Checks an app code (refusing replays) or, if allowed, uses up a backup code. */
    public function verifyCode(int $userId, string $code, bool $allowBackup = true): bool
    {
        $secret = $this->secret($userId);
        if ($secret === null) {
            return false;
        }
        $step = Totp::verify($secret, $code, time(), (int) get_user_meta($userId, self::META_LAST_STEP, true));
        if ($step !== null) {
            update_user_meta($userId, self::META_LAST_STEP, $step);
            return true;
        }
        if (!$allowBackup) {
            return false;
        }
        $hashes = $this->backupHashes($userId);
        $index = BackupCodes::match($code, $hashes);
        if ($index === null) {
            return false;
        }
        unset($hashes[$index]);
        update_user_meta($userId, self::META_BACKUP, array_values($hashes));
        AuditLog::record('2fa_backup_code_used', 'users', null, null, ['user_id' => $userId, 'left' => count($hashes)]);

        return true;
    }

    /** A one-time token linking the password step to the code step of a login. */
    public function createLoginToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        update_user_meta($userId, self::META_LOGIN, [
            'hash' => hash('sha256', $token),
            'expires' => time() + self::LOGIN_TTL,
            'attempts' => 0,
        ]);

        return $token;
    }

    public function loginTokenValid(int $userId, string $token): bool
    {
        $state = get_user_meta($userId, self::META_LOGIN, true);

        return is_array($state)
            && is_string($state['hash'] ?? null)
            && (int) ($state['expires'] ?? 0) > time()
            && (int) ($state['attempts'] ?? 0) < self::MAX_ATTEMPTS
            && hash_equals($state['hash'], hash('sha256', $token));
    }

    /** Counts a wrong code. Returns false once the token is used up and the login must restart. */
    public function recordFailedAttempt(int $userId): bool
    {
        $state = get_user_meta($userId, self::META_LOGIN, true);
        if (!is_array($state)) {
            return false;
        }
        $state['attempts'] = (int) ($state['attempts'] ?? 0) + 1;
        update_user_meta($userId, self::META_LOGIN, $state);
        AuditLog::record('2fa_login_failed', 'users', null, null, ['user_id' => $userId]);

        return $state['attempts'] < self::MAX_ATTEMPTS;
    }

    public function clearLoginToken(int $userId): void
    {
        delete_user_meta($userId, self::META_LOGIN);
    }

    private function secret(int $userId): ?string
    {
        $sealed = get_user_meta($userId, self::META_SECRET, true);

        return is_string($sealed) && $sealed !== '' ? $this->box()->open($sealed) : null;
    }

    /** @return list<string> */
    private function backupHashes(int $userId): array
    {
        $hashes = get_user_meta($userId, self::META_BACKUP, true);

        return is_array($hashes) ? array_values(array_filter($hashes, 'is_string')) : [];
    }
}
