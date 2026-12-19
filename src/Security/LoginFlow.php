<?php

declare(strict_types=1);

namespace ChickCRM\Security;

use WP_Error;
use WP_User;

/**
 * Adds the code step to wp-login.php for users who turned on two-step login,
 * throttles repeated password failures, and turns off login routes that skip the code step.
 */
final class LoginFlow
{
    private const ACTION = 'ccrm_2fa';
    private const THROTTLE_LIMIT = 10;
    private const THROTTLE_WINDOW = 900;

    public function __construct(private readonly TwoFactor $twoFactor = new TwoFactor())
    {
    }

    public function register(): void
    {
        // Application passwords log in without the code step, so they are off on this install.
        add_filter('wp_is_application_passwords_available', '__return_false');

        add_action('wp_login', [$this, 'interceptLogin'], 10, 2);
        add_action('login_form_' . self::ACTION, [$this, 'handleCode']);

        add_filter('authenticate', [$this, 'throttle'], 30, 2);
        add_action('wp_login_failed', [$this, 'recordFailure']);
        add_filter('login_message', static function (string $message): string {
            if (isset($_GET['ccrm_2fa']) && $_GET['ccrm_2fa'] === 'expired') {
                $message .= '<p class="message">Your two-step login timed out or had too many wrong codes. Sign in again.</p>';
            }
            return $message;
        });
    }

    /** After a correct password: if the user has two-step login, undo the login and ask for a code. */
    public function interceptLogin(string $login, WP_User $user): void
    {
        if (!$this->twoFactor->isEnabled($user->ID)) {
            return;
        }
        wp_clear_auth_cookie();
        wp_set_current_user(0);
        if (!function_exists('login_header')) {
            // Logged in from somewhere other than wp-login.php: refuse rather than skip the code.
            wp_die('Sign in at the login page to enter your two-step code.', 'Two-step login', ['response' => 403]);
        }
        $this->renderForm(
            $user->ID,
            $this->twoFactor->createLoginToken($user->ID),
            self::redirectTarget(),
            !empty($_POST['rememberme'])
        );
        exit;
    }

    public function handleCode(): void
    {
        $userId = isset($_POST['ccrm_user']) ? absint($_POST['ccrm_user']) : 0;
        $token = isset($_POST['ccrm_token']) ? sanitize_text_field(wp_unslash((string) $_POST['ccrm_token'])) : '';
        $code = isset($_POST['ccrm_code']) ? sanitize_text_field(wp_unslash((string) $_POST['ccrm_code'])) : '';
        $remember = !empty($_POST['rememberme']);
        $redirect = self::redirectTarget();

        if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $userId === 0 || !$this->twoFactor->loginTokenValid($userId, $token)) {
            wp_safe_redirect(add_query_arg('ccrm_2fa', 'expired', wp_login_url($redirect)));
            exit;
        }
        if (!$this->twoFactor->verifyCode($userId, $code)) {
            if (!$this->twoFactor->recordFailedAttempt($userId)) {
                $this->twoFactor->clearLoginToken($userId);
                wp_safe_redirect(add_query_arg('ccrm_2fa', 'expired', wp_login_url($redirect)));
                exit;
            }
            $this->renderForm($userId, $token, $redirect, $remember, 'That code is not right. Try the newest code in your app.');
            exit;
        }

        $this->twoFactor->clearLoginToken($userId);
        wp_set_auth_cookie($userId, $remember, is_ssl());
        wp_safe_redirect($redirect);
        exit;
    }

    /** Refuses further password attempts for a username from one address after repeated failures. */
    public function throttle(WP_User|WP_Error|null $user, string $username): WP_User|WP_Error|null
    {
        if ($username === '') {
            return $user;
        }
        if ((int) get_transient(self::throttleKey($username)) >= self::THROTTLE_LIMIT) {
            return new WP_Error('ccrm_throttled', 'Too many failed attempts. Wait 15 minutes and try again.');
        }

        return $user;
    }

    public function recordFailure(string $username): void
    {
        $key = self::throttleKey($username);
        set_transient($key, (int) get_transient($key) + 1, self::THROTTLE_WINDOW);
    }

    private static function throttleKey(string $username): string
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';

        return 'ccrm_lf_' . substr(hash('sha256', strtolower($username) . '|' . $ip), 0, 32);
    }

    private static function redirectTarget(): string
    {
        $raw = isset($_REQUEST['redirect_to']) ? wp_unslash((string) $_REQUEST['redirect_to']) : '';

        return wp_validate_redirect($raw !== '' ? $raw : home_url('/app'), home_url('/app'));
    }

    private function renderForm(int $userId, string $token, string $redirect, bool $remember, string $error = ''): void
    {
        $errors = new WP_Error();
        if ($error !== '') {
            $errors->add('ccrm_2fa', esc_html($error));
        }
        login_header('Two-step login', '', $errors);
        ?>
        <form name="ccrm2fa" id="loginform" action="<?php echo esc_url(site_url('wp-login.php?action=' . self::ACTION, 'login_post')); ?>" method="post" autocomplete="off">
            <p>Open your authenticator app and enter the 6-digit code for Chick CRM. Lost your phone? Enter one of your backup codes.</p>
            <p>
                <label for="ccrm_code">Code</label>
                <input type="text" name="ccrm_code" id="ccrm_code" class="input" inputmode="numeric" autocomplete="one-time-code" autofocus required />
            </p>
            <input type="hidden" name="ccrm_user" value="<?php echo esc_attr((string) $userId); ?>" />
            <input type="hidden" name="ccrm_token" value="<?php echo esc_attr($token); ?>" />
            <input type="hidden" name="redirect_to" value="<?php echo esc_attr($redirect); ?>" />
            <?php if ($remember) : ?><input type="hidden" name="rememberme" value="forever" /><?php endif; ?>
            <p class="submit"><input type="submit" class="button button-primary button-large" value="Verify" /></p>
        </form>
        <?php
        login_footer('ccrm_code');
    }
}
