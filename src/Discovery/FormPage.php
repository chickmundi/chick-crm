<?php

declare(strict_types=1);

namespace ChickCRM\Discovery;

use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\ValidationException;

/**
 * The client's side of the discovery wizard at /d/{token}: a plain HTML form (no JavaScript, no
 * account) that works on a phone. Submitting saves answers for David to review.
 */
final class FormPage
{
    private const MAX_POSTS_PER_HOUR = 20;
    private const MAX_BODY_BYTES = 200000;

    public function __construct(private readonly DiscoveryService $discovery = new DiscoveryService())
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'dispatch'], 2);
    }

    public static function url(string $token): string
    {
        return untrailingslashit(home_url('/')) . '/d/' . $token;
    }

    public function dispatch(): void
    {
        $path = '/' . trim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH), '/');
        $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = '/' . ltrim(substr($path, strlen($base)), '/');
        }
        if (preg_match('#^/d/([0-9a-f]{48})$#', $path, $m) !== 1) {
            return;
        }
        $form = $this->discovery->forToken($m[1]);
        if ($form === null) {
            $this->send(404, self::message('fr', 'Ce lien n’est pas valide.', 'This link is not valid.'));
        }
        $lang = (string) $form['language'];
        if ($form['status'] === 'submitted') {
            $this->send(200, self::message($lang, 'Merci ! Vos réponses ont bien été envoyées à Chick Service.', 'Thank you! Your answers were sent to Chick Service.'));
        }
        if (!DiscoveryService::isOpen($form)) {
            $this->send(410, self::message($lang, 'Ce lien a expiré. Demandez-en un nouveau à Chick Service.', 'This link has expired. Ask Chick Service for a new one.'));
        }
        $client = (new ClientRepository())->find((string) $form['client_id']);
        $name = (string) ($client['display_name'] ?? '');

        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        if ($method !== 'POST') {
            $this->send(200, self::render($form, $name, null, []));
        }

        $limitKey = 'ccrm_dsc_' . substr((string) $form['token_hash'], 0, 24);
        $posts = (int) get_transient($limitKey);
        $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
        if ($posts >= self::MAX_POSTS_PER_HOUR || $length > self::MAX_BODY_BYTES) {
            $this->send(429, self::message($lang, 'Trop d’envois. Réessayez plus tard.', 'Too many attempts. Please try again later.'));
        }
        set_transient($limitKey, $posts + 1, HOUR_IN_SECONDS);

        /** @var array<string, mixed> $post */
        $post = wp_unslash($_POST);
        if (trim((string) ($post['website_check'] ?? '')) !== '') {
            // Honeypot filled in: a bot. Pretend it worked.
            $this->send(200, self::message($lang, 'Merci !', 'Thank you!'));
        }
        try {
            $this->discovery->submit($form, $post);
        } catch (ValidationException $e) {
            if (isset($e->errors['form'])) {
                $this->send(410, self::message($lang, 'Ce lien a expiré. Demandez-en un nouveau à Chick Service.', 'This link has expired. Ask Chick Service for a new one.'));
            }
            $this->send(422, self::render($form, $name, $post, $e->errors));
        }
        $this->send(200, self::message($lang, 'Merci ! Vos réponses ont bien été envoyées à Chick Service. Nous vous recontactons bientôt.', 'Thank you! Your answers were sent to Chick Service. We will be in touch soon.'));
    }

    /**
     * @param array<string, mixed> $form
     * @param array<string, mixed>|null $post Values sent back after an error (null: first visit)
     * @param array<string, string> $errors
     */
    public static function render(array $form, string $clientName, ?array $post, array $errors): string
    {
        $lang = (string) $form['language'] === 'en' ? 'en' : 'fr';
        $fr = $lang === 'fr';
        $answers = is_array($post['q'] ?? null) ? $post['q'] : [];
        $others = is_array($post['other'] ?? null) ? $post['other'] : [];

        $html = '<header><p class="kicker">Chick Service</p><h1>' . self::e($fr ? 'Votre nouveau site web' : 'Your new website') . ($clientName !== '' ? ' — ' . self::e($clientName) : '') . '</h1>'
            . '<p>' . self::e($fr
                ? 'Voici quelques questions auxquelles nous n’avons pas pu répondre nous-mêmes. Répondez à ce que vous savez et laissez le reste vide. Cela prend environ 5 minutes.'
                : 'Here are a few questions we could not answer ourselves. Answer what you know and leave the rest empty. It takes about 5 minutes.') . '</p>'
            . '<p class="small">' . self::e($fr ? 'N’écrivez jamais de mot de passe dans ce formulaire.' : 'Never write passwords in this form.') . '</p></header>';
        if ($errors !== []) {
            $html .= '<p class="alert" role="alert">' . self::e($fr ? 'Certaines réponses sont à corriger (voir plus bas).' : 'Some answers need fixing (see below).') . '</p>';
        }
        $html .= '<form method="post" action="" accept-charset="utf-8">';
        foreach ($form['questions'] as $i => $q) {
            $key = (string) ($q['key'] ?? '');
            if (!Questions::exists($key)) {
                continue;
            }
            $d = Questions::describe($key, $lang);
            $id = 'q' . (int) $i;
            $name = 'q[' . self::e($key) . ']';
            $suggestion = is_string($q['suggestion'] ?? null) ? $q['suggestion'] : null;
            $value = $post !== null ? $answers[$key] ?? null : $suggestion;
            $error = $errors[$key] ?? null;
            $html .= '<div class="q' . ($error !== null ? ' has-error' : '') . '">';
            $help = $d['help'];
            $hint = $suggestion !== null && $post === null ? ($fr ? 'Nous avons trouvé ceci en ligne : vérifiez et corrigez au besoin.' : 'We found this online: please check it and correct it if needed.') : '';

            if ($d['kind'] === 'choices' || $d['kind'] === 'choice') {
                $html .= '<fieldset><legend>' . self::e($d['label']) . '</legend>' . ($help !== '' ? '<p class="help">' . self::e($help) . '</p>' : '');
                $picked = is_array($value) ? $value : (is_string($value) ? [$value] : []);
                foreach ($d['options'] as $j => $option) {
                    $type = $d['kind'] === 'choices' ? 'checkbox' : 'radio';
                    $html .= '<label class="opt"><input type="' . $type . '" name="' . $name . ($type === 'checkbox' ? '[]' : '') . '" value="' . self::e($option) . '"'
                        . (in_array($option, $picked, true) ? ' checked' : '') . ' id="' . $id . '_' . $j . '"> ' . self::e($option) . '</label>';
                }
                $otherValue = is_string($others[$key] ?? null) ? $others[$key] : '';
                $html .= '<label class="other">' . self::e($fr ? 'Autre :' : 'Other:') . ' <input type="text" maxlength="200" name="other[' . self::e($key) . ']" value="' . self::e($otherValue) . '"></label></fieldset>';
            } else {
                $html .= '<label for="' . $id . '">' . self::e($d['label']) . '</label>' . ($help !== '' ? '<p class="help">' . self::e($help) . '</p>' : '');
                if ($hint !== '') {
                    $html .= '<p class="hint">' . self::e($hint) . '</p>';
                }
                $text = is_string($value) ? $value : '';
                if ($d['kind'] === 'longtext' || $d['kind'] === 'lines') {
                    $rows = $d['kind'] === 'longtext' ? 4 : max(3, min(8, substr_count($text, "\n") + 2));
                    $html .= '<textarea id="' . $id . '" name="' . $name . '" rows="' . $rows . '" maxlength="4000">' . self::e($text) . '</textarea>';
                } else {
                    $type = match ($d['kind']) { 'email' => 'email', 'url' => 'url', default => 'text' };
                    // type=url refuses "example.ca" without https://, which clients often type: accept text and fix it on save.
                    $html .= '<input id="' . $id . '" type="' . ($type === 'url' ? 'text' : $type) . '" inputmode="' . ($type === 'url' ? 'url' : ($type === 'email' ? 'email' : 'text')) . '" name="' . $name . '" maxlength="500" value="' . self::e($text) . '">';
                }
            }
            if ($error !== null) {
                $html .= '<p class="error">' . self::e($error) . '</p>';
            }
            $html .= '</div>';
        }
        $html .= '<div class="hp" aria-hidden="true"><label>Website <input type="text" name="website_check" tabindex="-1" autocomplete="off"></label></div>'
            . '<button type="submit">' . self::e($fr ? 'Envoyer mes réponses' : 'Send my answers') . '</button></form>'
            . '<footer>' . self::e($fr ? 'Vos réponses sont envoyées uniquement à Chick Service.' : 'Your answers go only to Chick Service.') . '</footer>';

        return self::page($lang, $fr ? 'Questions pour votre site web' : 'Questions for your website', $html);
    }

    private static function message(string $lang, string $fr, string $en): string
    {
        return self::page($lang === 'en' ? 'en' : 'fr', 'Chick Service', '<header><p class="kicker">Chick Service</p></header><p class="done">' . self::e($lang === 'en' ? $en : $fr) . '</p>');
    }

    private static function page(string $lang, string $title, string $body): string
    {
        return '<!DOCTYPE html><html lang="' . $lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . self::e($title) . '</title><style nonce="__NONCE__">' . self::CSS . '</style></head><body><main>'
            . $body . '</main></body></html>';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private function send(int $status, string $html): never
    {
        $nonce = bin2hex(random_bytes(16));
        $html = str_replace('__NONCE__', $nonce, $html);
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private, max-age=0');
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
        header('X-Frame-Options: DENY');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        echo $html;
        exit;
    }

    private const CSS = <<<'CSS'
:root{color-scheme:light}
body{margin:0;background:#f4f4f2;color:#1d1d1b;font:16px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:680px;margin:24px auto;background:#fff;padding:36px 40px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.kicker{text-transform:uppercase;letter-spacing:.08em;font-size:12px;color:#8a6d1f;margin:0 0 4px}
h1{font-size:24px;line-height:1.25;margin:0 0 12px}
.small,.help,.hint{font-size:14px;color:#666;margin:2px 0 8px}
.hint{color:#8a6d1f}
.q{margin:0 0 22px}
.q>label,legend{display:block;font-weight:600;margin-bottom:2px;padding:0}
fieldset{border:0;margin:0;padding:0}
input[type=text],input[type=email],textarea{width:100%;box-sizing:border-box;font:inherit;padding:9px 11px;border:1px solid #cfccc4;border-radius:6px;background:#fff}
textarea{resize:vertical}
input:focus,textarea:focus{outline:2px solid #c2410c;outline-offset:1px}
.opt{display:block;margin:6px 0}
.other{display:block;margin-top:8px;font-size:14px}
.other input{margin-top:4px}
.has-error input,.has-error textarea{border-color:#b42318}
.error,.alert{color:#b42318;font-size:14px;margin:6px 0 0}
.alert{background:#fef3f2;border:1px solid #fecdca;padding:10px 12px;border-radius:6px;margin-bottom:18px}
button{font:inherit;font-weight:600;padding:12px 20px;border:0;border-radius:6px;background:#c2410c;color:#fff;cursor:pointer;width:100%}
.hp{position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden}
.done{font-size:18px}
footer{margin-top:24px;color:#777;font-size:13px}
@media (max-width:640px){main{margin:0;padding:24px 18px;border-radius:0}}
CSS;
}
