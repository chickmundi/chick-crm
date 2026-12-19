<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\Money;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Security\TwoFactor;

/**
 * /finance-print/{id}: a quote or invoice as a clean page for signed-in finance users. The browser's
 * "Save as PDF" makes the PDF to send, so nothing is installed or paid for, and nothing is sent by
 * the CRM itself.
 */
final class PrintPage
{
    private const LABELS = [
        'fr' => [
            'quote' => 'Devis', 'invoice' => 'Facture', 'draft' => 'BROUILLON : document non valide', 'void' => 'ANNULÉ',
            'number' => 'N°', 'date' => 'Date', 'due' => 'Échéance', 'valid' => 'Valide jusqu’au', 'bill_to' => 'Facturé à', 'for' => 'Pour :',
            'description' => 'Description', 'qty' => 'Qté', 'unit' => 'Prix unitaire', 'amount' => 'Montant', 'subtotal' => 'Sous-total',
            'total' => 'Total', 'paid' => 'Payé', 'balance' => 'Solde dû', 'payment' => 'Paiement', 'notes' => 'Notes', 'terms' => 'Conditions',
            'reg' => 'n° d’inscription', 'quote_ref' => 'Selon le devis', 'print' => 'Imprimer ou PDF', 'not_taxable' => 'non taxable',
        ],
        'en' => [
            'quote' => 'Quote', 'invoice' => 'Invoice', 'draft' => 'DRAFT: not a valid document', 'void' => 'VOID',
            'number' => 'No.', 'date' => 'Date', 'due' => 'Due date', 'valid' => 'Valid until', 'bill_to' => 'Bill to', 'for' => 'For:',
            'description' => 'Description', 'qty' => 'Qty', 'unit' => 'Unit price', 'amount' => 'Amount', 'subtotal' => 'Subtotal',
            'total' => 'Total', 'paid' => 'Paid', 'balance' => 'Balance due', 'payment' => 'Payment', 'notes' => 'Notes', 'terms' => 'Terms',
            'reg' => 'registration no.', 'quote_ref' => 'Per quote', 'print' => 'Print or PDF', 'not_taxable' => 'not taxable',
        ],
    ];

    public function __construct(private readonly FinanceService $finance = new FinanceService())
    {
    }

    public function register(): void
    {
        add_action('init', [$this, 'dispatch'], 2);
    }

    public static function url(string $id): string
    {
        return untrailingslashit(home_url('/')) . '/finance-print/' . $id;
    }

    public function dispatch(): void
    {
        $path = '/' . trim((string) parse_url(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', PHP_URL_PATH), '/');
        $base = rtrim((string) parse_url(home_url('/'), PHP_URL_PATH), '/');
        if ($base !== '' && str_starts_with($path, $base)) {
            $path = '/' . ltrim(substr($path, strlen($base)), '/');
        }
        if (preg_match('#^/finance-print/([0-9a-fA-F-]{36})$#', $path, $m) !== 1) {
            return;
        }
        $id = strtolower($m[1]);
        if (!is_user_logged_in()) {
            wp_safe_redirect(wp_login_url(self::url($id)));
            exit;
        }
        $userId = get_current_user_id();
        $twoFactor = new TwoFactor();
        if (!current_user_can(Capabilities::ACCESS) || !current_user_can(Capabilities::FINANCE_READ)
            || ($twoFactor->isRequired($userId) && !$twoFactor->isEnabled($userId))) {
            $this->send(403, '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Chick Service</title></head><body><p>You do not have access to this document.</p></body></html>');
        }
        try {
            $doc = $this->finance->get($id);
        } catch (NotFoundException) {
            $this->send(404, '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Chick Service</title></head><body><p>Document not found.</p></body></html>');
        }
        if ($doc['seller'] === null) {
            $doc['seller'] = FinanceSettings::get();
        }
        if ($doc['buyer'] === null) {
            $doc['buyer'] = (new ClientRepository())->find((string) $doc['client_id']) ?? [];
        }
        $nonce = bin2hex(random_bytes(16));
        $this->send(200, self::render($doc, $nonce), $nonce);
    }

    /**
     * Every value is escaped.
     *
     * @param array<string, mixed> $doc FinanceService::get() plus seller and buyer arrays
     */
    public static function render(array $doc, string $nonce = ''): string
    {
        $lang = $doc['language'] === 'en' ? 'en' : 'fr';
        $t = self::LABELS[$lang];
        $cur = (string) $doc['currency'];
        $money = static fn (int $minor): string => self::e(self::money($minor, $cur, $lang));
        /** @var array<string, mixed> $seller */
        $seller = is_array($doc['seller']) ? $doc['seller'] : [];
        /** @var array<string, mixed> $buyer */
        $buyer = is_array($doc['buyer']) ? $doc['buyer'] : [];
        $kind = $doc['kind'] === 'quote' ? $t['quote'] : $t['invoice'];

        $h = '<header><div class="seller"><strong>' . self::e((string) ($seller['business_name'] ?? '')) . '</strong>' . self::lines((string) ($seller['address'] ?? ''));
        foreach (['phone', 'email', 'website'] as $k) {
            if (($seller[$k] ?? '') !== '') {
                $h .= '<br>' . self::e((string) $seller[$k]);
            }
        }
        $h .= '</div><div class="doc"><h1>' . self::e($kind) . '</h1><table class="meta">';
        $h .= '<tr><th>' . self::e($t['number']) . '</th><td>' . self::e((string) ($doc['number'] ?? '—')) . '</td></tr>';
        $h .= '<tr><th>' . self::e($t['date']) . '</th><td>' . self::e((string) ($doc['issue_date'] ?? '—')) . '</td></tr>';
        if ($doc['due_date'] !== null) {
            $h .= '<tr><th>' . self::e($doc['kind'] === 'quote' ? $t['valid'] : $t['due']) . '</th><td>' . self::e((string) $doc['due_date']) . '</td></tr>';
        }
        if (($doc['quote_number'] ?? null) !== null) {
            $h .= '<tr><th>' . self::e($t['quote_ref']) . '</th><td>' . self::e((string) $doc['quote_number']) . '</td></tr>';
        }
        $h .= '</table></div></header>';

        $billTo = '<section class="to"><h2>' . self::e($t['bill_to']) . '</h2><strong>' . self::e((string) (($buyer['legal_name'] ?? '') !== '' && ($buyer['legal_name'] ?? null) !== null ? $buyer['legal_name'] : ($buyer['display_name'] ?? ''))) . '</strong>';
        $place = implode(', ', array_filter([(string) ($buyer['city'] ?? ''), (string) ($buyer['region'] ?? ''), (string) ($buyer['country'] ?? '')], static fn (string $v): bool => $v !== ''));
        foreach ([(string) ($buyer['address_line'] ?? ''), $place, (string) ($buyer['email'] ?? '')] as $v) {
            if ($v !== '') {
                $billTo .= '<br>' . self::e($v);
            }
        }
        $billTo .= '</section>';
        if (($doc['title'] ?? '') !== '' && $doc['title'] !== null) {
            $billTo .= '<p class="title"><strong>' . self::e($t['for']) . '</strong> ' . self::e((string) $doc['title']) . '</p>';
        }

        $rows = '';
        foreach ($doc['lines'] as $line) {
            $rows .= '<tr><td>' . self::lines((string) $line['description'], false) . (!$line['taxable'] && $doc['taxes'] !== [] ? ' <span class="muted">(' . self::e($t['not_taxable']) . ')</span>' : '') . '</td>'
                . '<td class="n">' . self::e(str_replace('.', $lang === 'fr' ? ',' : '.', (string) $line['quantity'])) . '</td>'
                . '<td class="n">' . $money((int) $line['unit_price_minor']) . '</td><td class="n">' . $money((int) $line['total_minor']) . '</td></tr>';
        }
        $table = '<table class="lines"><thead><tr><th>' . self::e($t['description']) . '</th><th class="n">' . self::e($t['qty']) . '</th><th class="n">' . self::e($t['unit'])
            . '</th><th class="n">' . self::e($t['amount']) . '</th></tr></thead><tbody>' . $rows . '</tbody></table>';

        $sum = '<table class="sum"><tr><th>' . self::e($t['subtotal']) . '</th><td>' . $money((int) $doc['subtotal_minor']) . '</td></tr>';
        foreach ($doc['taxes'] as $tax) {
            $name = $lang === 'fr' ? (Taxes::NAMES_FR[$tax['name']] ?? $tax['name']) : $tax['name'];
            $regNo = $tax['key'] === 'qst' ? (string) ($seller['qst_number'] ?? '') : (string) ($seller['gst_number'] ?? '');
            $rate = $lang === 'fr' ? str_replace('.', ',', (string) $tax['rate_text']) . ' %' : $tax['rate_text'] . '%';
            $sum .= '<tr><th>' . self::e($name . ' ' . $rate) . ($regNo !== '' ? '<br><span class="muted">' . self::e($t['reg'] . ' ' . $regNo) . '</span>' : '') . '</th><td>' . $money((int) $tax['amount_minor']) . '</td></tr>';
        }
        $sum .= '<tr class="total"><th>' . self::e($t['total'] . ' (' . $cur . ')') . '</th><td>' . $money((int) $doc['total_minor']) . '</td></tr>';
        if ($doc['kind'] === 'invoice' && (int) $doc['paid_minor'] > 0) {
            $sum .= '<tr><th>' . self::e($t['paid']) . '</th><td>' . $money(-(int) $doc['paid_minor']) . '</td></tr>';
            $sum .= '<tr class="total"><th>' . self::e($t['balance']) . '</th><td>' . $money((int) $doc['balance_minor']) . '</td></tr>';
        }
        $sum .= '</table>';

        $foot = '';
        if ($doc['kind'] === 'invoice' && ($seller['payment_instructions'] ?? '') !== '') {
            $foot .= '<h2>' . self::e($t['payment']) . '</h2><p>' . self::lines((string) $seller['payment_instructions'], false) . '</p>';
        }
        foreach (['notes', 'terms'] as $k) {
            if (($doc[$k] ?? '') !== '' && $doc[$k] !== null) {
                $foot .= '<h2>' . self::e($t[$k]) . '</h2><p>' . self::lines((string) $doc[$k], false) . '</p>';
            }
        }

        $banner = $doc['status'] === 'draft' ? '<p class="banner">' . self::e($t['draft']) . '</p>'
            : ($doc['status'] === 'void' ? '<p class="banner">' . self::e($t['void']) . '</p>' : '');
        $title = self::e($kind . ' ' . (string) ($doc['number'] ?? '') . ' · ' . (string) ($seller['business_name'] ?? ''));
        $n = self::e($nonce);
        $script = $nonce !== '' ? '<script nonce="' . $n . '">var b=document.getElementById("print");if(b){b.addEventListener("click",function(){window.print();});}'
            . 'if(/[?&]print=1/.test(location.search)){window.addEventListener("load",function(){window.print();});}</script>' : '';

        return '<!DOCTYPE html><html lang="' . $lang . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><title>' . $title . '</title>'
            . '<style' . ($nonce !== '' ? ' nonce="' . $n . '"' : '') . '>' . self::CSS . '</style></head><body>'
            . '<div class="toolbar"><button id="print" type="button">' . self::e($t['print']) . '</button></div>'
            . '<main>' . $banner . $h . $billTo . $table . $sum . $foot . '</main>' . $script . '</body></html>';
    }

    /** "1 234,50 $" in French, "$1,234.50" in English; USD and XAF are labelled. */
    public static function money(int $minor, string $currency, string $lang): string
    {
        $decimals = Money::DECIMALS[$currency];
        $negative = $minor < 0;
        $abs = abs($minor);
        $major = intdiv($abs, 10 ** $decimals);
        $fraction = $decimals > 0 ? str_pad((string) ($abs % (10 ** $decimals)), $decimals, '0', STR_PAD_LEFT) : '';
        if ($lang === 'fr') {
            $num = number_format($major, 0, ',', "\u{202F}") . ($decimals > 0 ? ',' . $fraction : '');
            $text = $num . "\u{00A0}" . ['CAD' => '$', 'USD' => '$' . "\u{00A0}US", 'XAF' => 'FCFA'][$currency];
        } else {
            $num = number_format($major) . ($decimals > 0 ? '.' . $fraction : '');
            $text = ['CAD' => '$', 'USD' => 'US$', 'XAF' => "FCFA\u{00A0}"][$currency] . $num;
        }

        return ($negative ? '−' : '') . $text;
    }

    private static function lines(string $text, bool $leadingBreak = true): string
    {
        $parts = array_filter(array_map('trim', explode("\n", $text)), static fn (string $l): bool => $l !== '');
        if ($parts === []) {
            return '';
        }

        return ($leadingBreak ? '<br>' : '') . implode('<br>', array_map([self::class, 'e'], $parts));
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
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
body{margin:0;background:#f4f4f2;color:#1d1d1b;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Helvetica,Arial,sans-serif}
main{max-width:800px;margin:16px auto 32px;background:#fff;padding:48px 56px;border-radius:8px;box-shadow:0 1px 3px rgba(0,0,0,.08)}
.toolbar{max-width:800px;margin:16px auto 0;text-align:right}
.toolbar button{font:inherit;padding:8px 14px;border:1px solid #1d1d1b;background:#1d1d1b;color:#fff;border-radius:6px;cursor:pointer}
header{display:flex;justify-content:space-between;gap:32px;margin-bottom:32px}
.seller strong{font-size:17px}
h1{font-size:26px;margin:0 0 8px;text-align:right;text-transform:uppercase;letter-spacing:.04em}
h2{font-size:13px;text-transform:uppercase;letter-spacing:.06em;color:#666;margin:24px 0 6px}
.meta th{text-align:left;font-weight:normal;color:#666;padding:1px 12px 1px 0}
.meta td{text-align:right}
.to{margin-bottom:12px}
.title{margin:12px 0 20px}
table.lines{width:100%;border-collapse:collapse;margin-top:8px}
.lines th{text-align:left;border-bottom:2px solid #1d1d1b;padding:6px 8px;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
.lines td{border-bottom:1px solid #e6e3dc;padding:8px;vertical-align:top}
.n,.lines th.n{text-align:right;white-space:nowrap}
table.sum{margin:16px 0 0 auto;border-collapse:collapse;min-width:300px}
.sum th{text-align:left;font-weight:normal;padding:4px 16px 4px 0}
.sum td{text-align:right;padding:4px 0;white-space:nowrap}
.sum .total th,.sum .total td{font-weight:700;border-top:1px solid #1d1d1b;padding-top:8px}
.muted{color:#777;font-size:12px}
.banner{background:#fdecd2;color:#8a4b08;text-align:center;font-weight:700;padding:8px;border-radius:4px;margin:0 0 24px}
@media print{body{background:#fff}.toolbar{display:none}main{box-shadow:none;margin:0;padding:0;max-width:none}}
CSS;
}
