<?php

declare(strict_types=1);

namespace ChickCRM\Reports;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Security\TwoFactor;

/**
 * Serves a report as a clean page that prints well (the browser's "Save as PDF" makes the PDF, so
 * there is nothing to install or pay for):
 * - /report-print/{id}: for signed-in CRM users, drafts included.
 * - /r/{token}: the private share link of a final version, until it expires.
 */
final class ReportPage
{
    public function __construct(private readonly ReportService $reports = new ReportService())
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'dispatch'], 2);
    }

    public static function shareUrl(string $token): string
    {
        return untrailingslashit(home_url('/')) . '/r/' . $token;
    }

    public static function printUrl(string $id): string
    {
        return untrailingslashit(home_url('/')) . '/report-print/' . $id;
    }

    public function dispatch(): void
    {
        $path = '/' . trim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH), '/');
        $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = '/' . ltrim(substr($path, strlen($base)), '/');
        }
        if (preg_match('#^/r/([0-9a-f]{48})$#', $path, $m) === 1) {
            $report = $this->reports->forShareToken($m[1]);
            if ($report === null) {
                $this->send(404, self::message('This link has expired or was turned off. Ask Chick Service for a new one.'));
            }
            $nonce = bin2hex(random_bytes(16));
            $this->send(200, self::render($report, false, $nonce), $nonce);
        }
        if (preg_match('#^/report-print/([0-9a-fA-F-]{36})$#', $path, $m) === 1) {
            if (!is_user_logged_in()) {
                wp_safe_redirect(wp_login_url(self::printUrl(strtolower($m[1]))));
                exit;
            }
            $userId = get_current_user_id();
            $twoFactor = new TwoFactor();
            if (!current_user_can(Capabilities::ACCESS) || !current_user_can(Capabilities::CLIENTS_READ)
                || ($twoFactor->isRequired($userId) && !$twoFactor->isEnabled($userId))) {
                $this->send(403, self::message('You do not have access to this report.'));
            }
            try {
                $report = $this->reports->get(strtolower($m[1]));
            } catch (NotFoundException) {
                $this->send(404, self::message('Report not found.'));
            }
            $nonce = bin2hex(random_bytes(16));
            $this->send(200, self::render($report, true, $nonce), $nonce);
        }
    }

    /**
     * The whole page. Every piece of text is escaped; only [n] citations and http(s) links become
     * markup.
     *
     * @param array<string, mixed> $report As returned by ReportService::get()
     */
    public static function render(array $report, bool $internal, string $nonce = ''): string
    {
        $lang = ReportText::language($report['language'] ?? 'en');
        $fr = $lang === 'fr';
        $sources = is_array($report['cited_sources'] ?? null) ? $report['cited_sources'] : [];
        $known = [];
        foreach ($sources as $s) {
            $known[(int) $s['n']] = true;
        }
        $date = substr((string) ($report['finalized_at'] ?? $report['updated_at'] ?? ''), 0, 10);
        $draft = ($report['status'] ?? '') !== 'final';

        $html = '<header><p class="kicker">Chick Service</p><h1>' . self::e((string) $report['title']) . '</h1><p class="meta">'
            . self::e(sprintf($fr ? 'Version %d · %s' : 'Version %d · %s', (int) $report['version'], $date))
            . ($draft ? ' · <strong>' . ($fr ? 'Brouillon' : 'Draft') . '</strong>' : '') . '</p></header>';
        foreach ((array) $report['sections'] as $section) {
            $body = trim((string) ($section['body'] ?? ''));
            if ($body === '') {
                continue;
            }
            $html .= '<section><h2>' . self::e((string) $section['title']) . '</h2>' . self::body($body, $known) . '</section>';
        }
        if ($sources !== []) {
            $html .= '<section class="sources"><h2>' . ($fr ? 'Sources' : 'Sources') . '</h2><ol>';
            foreach ($sources as $s) {
                $n = (int) $s['n'];
                $label = self::e((string) $s['label']);
                $url = is_string($s['url'] ?? null) ? self::safeUrl($s['url']) : null;
                $html .= '<li id="src-' . $n . '" value="' . $n . '">' . $label
                    . ($url !== null ? ' — <a href="' . self::e($url) . '" rel="noopener noreferrer nofollow">' . self::e($url) . '</a>' : '') . '</li>';
            }
            $html .= '</ol></section>';
        }
        $html .= '<footer>' . self::e($fr
            ? 'Préparé par Chick Service à partir de sources publiques vérifiées et des informations fournies par le client.'
            : 'Prepared by Chick Service from verified public sources and information provided by the client.') . '</footer>';

        $toolbar = $internal ? '<div class="toolbar"><button type="button" id="print">' . ($fr ? 'Imprimer ou enregistrer en PDF' : 'Print or save as PDF') . '</button></div>' : '';
        $script = $nonce !== '' ? '<script nonce="' . self::e($nonce) . '">'
            . 'var b=document.getElementById("print");if(b){b.addEventListener("click",function(){window.print();});}'
            . 'if(/[?&]print=1/.test(location.search)){window.addEventListener("load",function(){window.print();});}</script>' : '';

        return '<!DOCTYPE html><html lang="' . $lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex, nofollow"><title>' . self::e((string) $report['title']) . '</title>'
            . '<style' . ($nonce !== '' ? ' nonce="' . self::e($nonce) . '"' : '') . '>' . self::CSS . '</style></head><body>'
            . $toolbar . '<main' . ($draft ? ' class="draft"' : '') . '>' . $html . '</main>' . $script . '</body></html>';
    }

    /** @param array<int, true> $known */
    private static function body(string $body, array $known): string
    {
        $out = '';
        foreach (preg_split('/\n{2,}/', $body) ?: [] as $block) {
            // Group consecutive lines into bullet lists ("- ") and paragraphs.
            $groups = [];
            foreach (explode("\n", $block) as $line) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $bullet = str_starts_with($line, '- ') || str_starts_with($line, '• ');
                $type = $bullet ? 'ul' : 'p';
                $text = $bullet ? trim(mb_substr($line, 2)) : $line;
                $last = count($groups) - 1;
                if ($last >= 0 && $groups[$last]['type'] === $type) {
                    $groups[$last]['lines'][] = $text;
                } else {
                    $groups[] = ['type' => $type, 'lines' => [$text]];
                }
            }
            foreach ($groups as $group) {
                $items = array_map(static fn (string $l): string => self::inline($l, $known), $group['lines']);
                $out .= $group['type'] === 'ul'
                    ? '<ul><li>' . implode('</li><li>', $items) . '</li></ul>'
                    : '<p>' . implode('<br>', $items) . '</p>';
            }
        }

        return $out;
    }

    /** @param array<int, true> $known */
    private static function inline(string $text, array $known): string
    {
        $parts = preg_split('#(https?://[^\s<>"\]\[]+|\[\d{1,3}\])#i', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
        $out = '';
        foreach ($parts as $part) {
            if (preg_match('/^\[(\d{1,3})\]$/', $part, $m) === 1 && isset($known[(int) $m[1]])) {
                $out .= '<sup><a href="#src-' . (int) $m[1] . '">' . (int) $m[1] . '</a></sup>';
            } elseif (preg_match('#^https?://#i', $part) === 1) {
                $trail = '';
                if (preg_match('/[.,;:!?)]+$/', $part, $t) === 1) {
                    $trail = $t[0];
                    $part = substr($part, 0, -strlen($trail));
                }
                $url = self::safeUrl($part);
                $out .= ($url !== null ? '<a href="' . self::e($url) . '" rel="noopener noreferrer nofollow">' . self::e($part) . '</a>' : self::e($part)) . self::e($trail);
            } else {
                $out .= self::e($part);
            }
        }

        return $out;
    }

    private static function safeUrl(string $url): ?string
    {
        $parts = parse_url($url);

        return is_array($parts) && in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) && !empty($parts['host']) && !isset($parts['user'])
            ? $url : null;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function message(string $text): string
    {
        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow"><title>Chick Service</title></head><body><p>'
            . self::e($text) . '</p></body></html>';
    }

    private function send(int $status, string $html, string $nonce = 'none'): never
    {
        status_header($status);
        nocache_headers();
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private, max-age=0');
        header("Content-Security-Policy: default-src 'none'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'");
        header('X-Frame-Options: DENY');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('X-Content-Type-Options: nosniff');
        echo $html;
        exit;
    }

    private const CSS = <<<'CSS'
:root{color-scheme:light}
body{margin:0;background:#f4f4f2;color:#1d1d1b;font:16px/1.55 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:780px;margin:24px auto;background:#fff;padding:48px 56px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.toolbar{max-width:780px;margin:16px auto 0;text-align:right}
.toolbar button{font:inherit;padding:8px 14px;border:1px solid #1d1d1b;background:#1d1d1b;color:#fff;border-radius:6px;cursor:pointer}
.kicker{text-transform:uppercase;letter-spacing:.08em;font-size:12px;color:#8a6d1f;margin:0 0 4px}
h1{font-size:28px;line-height:1.2;margin:0 0 6px}
.meta{color:#666;margin:0 0 28px;font-size:14px}
h2{font-size:19px;margin:32px 0 10px;padding-bottom:6px;border-bottom:1px solid #e6e3dc}
p{margin:0 0 12px}
ul{margin:0 0 12px;padding-left:22px}
li{margin:0 0 4px}
sup a{color:#8a6d1f;text-decoration:none;font-size:11px;padding-left:1px}
a{color:#3b5bdb;word-break:break-word}
.sources ol{font-size:13px;color:#444;padding-left:26px}
footer{margin-top:36px;padding-top:12px;border-top:1px solid #e6e3dc;color:#777;font-size:12px}
main.draft{background-image:repeating-linear-gradient(-45deg,transparent 0 120px,rgba(200,0,0,.03) 120px 240px)}
@media (max-width:640px){main{margin:0;padding:28px 20px;border-radius:0}}
@media print{body{background:#fff}main{box-shadow:none;margin:0;padding:0;max-width:none}.toolbar{display:none}a{color:#1d1d1b}h2{break-after:avoid}li,p{break-inside:avoid}}
CSS;
}
