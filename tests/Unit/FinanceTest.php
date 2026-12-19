<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Core\ValidationException;
use ChickCRM\Finance\Calculator;
use ChickCRM\Finance\FinanceService;
use ChickCRM\Finance\Numbering;
use ChickCRM\Finance\PrintPage;
use ChickCRM\Finance\Taxes;
use PHPUnit\Framework\TestCase;

final class FinanceTest extends TestCase
{
    public function testLinesArePricedInMinorUnits(): void
    {
        $lines = Calculator::lines([
            ['description' => 'Website design', 'quantity' => '1', 'unit_price' => '2500'],
            ['description' => 'Hosting <b>setup</b>', 'quantity' => '2.5', 'unit_price' => '19.99', 'taxable' => false],
        ], 'CAD');
        self::assertSame(250000, $lines[0]['total_minor']);
        self::assertSame('Hosting setup', $lines[1]['description']);
        self::assertSame('2.5', $lines[1]['quantity']);
        self::assertSame(4998, $lines[1]['total_minor']); // 2.5 × 19.99 = 49.975 → 49.98
        self::assertFalse($lines[1]['taxable']);
    }

    public function testQuebecTaxesOnTaxableLinesOnly(): void
    {
        $lines = Calculator::lines([
            ['description' => 'Design', 'quantity' => 1, 'unit_price' => '1000.00'],
            ['description' => 'Domain (paid for the client)', 'quantity' => 1, 'unit_price' => '20'],
        ], 'CAD');
        $lines[1]['taxable'] = false;
        $t = Calculator::totals($lines, 'gst_qst', 'CAD');
        self::assertSame(102000, $t['subtotal_minor']);
        self::assertSame(['GST', 'QST'], array_column($t['taxes'], 'name'));
        self::assertSame([5000, 9975], array_column($t['taxes'], 'amount_minor')); // 50.00 and 99.75
        self::assertSame('9.975', $t['taxes'][1]['rate_text']);
        self::assertSame(102000 + 14975, $t['total_minor']);
    }

    public function testRatesMatchTheCurrentCanadianRates(): void
    {
        self::assertSame([13000], array_column(Taxes::components('hst13'), 'rate'));
        self::assertSame([14000], array_column(Taxes::components('hst14'), 'rate'));
        self::assertSame([15000], array_column(Taxes::components('hst15'), 'rate'));
        self::assertSame([], Taxes::components('none'));
    }

    public function testXafHasNoDecimals(): void
    {
        $lines = Calculator::lines([['description' => 'Site vitrine', 'quantity' => '1', 'unit_price' => '450 000']], 'XAF');
        self::assertSame(450000, $lines[0]['total_minor']);
        $this->expectException(ValidationException::class);
        Calculator::lines([['description' => 'x', 'quantity' => '1', 'unit_price' => '10.5']], 'XAF');
    }

    /** @return iterable<string, array{0: mixed}> */
    public static function badLines(): iterable
    {
        yield 'not a list' => [['description' => 'x']];
        yield 'empty description' => [[['description' => ' ', 'quantity' => 1, 'unit_price' => '1']]];
        yield 'zero quantity' => [[['description' => 'x', 'quantity' => '0', 'unit_price' => '1']]];
        yield 'three decimals' => [[['description' => 'x', 'quantity' => '1.234', 'unit_price' => '1']]];
        yield 'price is text' => [[['description' => 'x', 'quantity' => '1', 'unit_price' => 'abc']]];
    }

    /** @dataProvider badLines */
    public function testBadLinesAreRefused(mixed $lines): void
    {
        $this->expectException(ValidationException::class);
        Calculator::lines($lines, 'CAD');
    }

    public function testNumbersArePaddedPerYear(): void
    {
        self::assertSame('INV-2027-0042', Numbering::format('INV', 2027, 42));
    }

    public function testOverdueAndExpiryFlags(): void
    {
        $base = ['currency' => 'CAD', 'subtotal_minor' => 10000, 'tax_minor' => 0, 'total_minor' => 10000, 'paid_minor' => 2500];
        $inv = FinanceService::decorate($base + ['kind' => 'invoice', 'status' => 'issued', 'due_date' => '2027-01-10'], '2027-01-15');
        self::assertTrue($inv['overdue']);
        self::assertSame(5, $inv['days_overdue']);
        self::assertSame('75.00', $inv['balance']);
        $paid = FinanceService::decorate(['paid_minor' => 10000, 'kind' => 'invoice', 'status' => 'paid', 'due_date' => '2027-01-10'] + $base, '2027-01-15');
        self::assertFalse($paid['overdue']);
        self::assertSame(0, $paid['balance_minor']);
        $draft = FinanceService::decorate($base + ['kind' => 'invoice', 'status' => 'draft', 'due_date' => '2027-01-10'], '2027-01-15');
        self::assertFalse($draft['overdue']);
        $quote = FinanceService::decorate($base + ['kind' => 'quote', 'status' => 'sent', 'due_date' => '2027-01-14'], '2027-01-15');
        self::assertTrue($quote['expired']);
    }

    public function testMoneyFormatsPerLanguage(): void
    {
        self::assertSame("1\u{202F}234,50\u{00A0}$", PrintPage::money(123450, 'CAD', 'fr'));
        self::assertSame('$1,234.50', PrintPage::money(123450, 'CAD', 'en'));
        self::assertSame("450\u{202F}000\u{00A0}FCFA", PrintPage::money(450000, 'XAF', 'fr'));
        self::assertSame('US$0.05', PrintPage::money(5, 'USD', 'en'));
        self::assertSame('−$10.00', PrintPage::money(-1000, 'CAD', 'en'));
    }

    public function testPrintedInvoiceShowsTaxNumbersAndEscapesText(): void
    {
        $lines = Calculator::lines([['description' => "Design <script>alert(1)</script>\nSecond line", 'quantity' => 1, 'unit_price' => '100']], 'CAD');
        $totals = Calculator::totals($lines, 'gst_qst', 'CAD');
        $doc = FinanceService::decorate([
            'id' => 'x', 'kind' => 'invoice', 'number' => 'INV-2027-0001', 'status' => 'issued', 'language' => 'fr', 'currency' => 'CAD',
            'title' => 'Site <i>web</i>', 'issue_date' => '2027-01-01', 'due_date' => '2027-01-31', 'lines' => $lines, 'taxes' => $totals['taxes'],
            'subtotal_minor' => $totals['subtotal_minor'], 'tax_minor' => $totals['tax_minor'], 'total_minor' => $totals['total_minor'], 'paid_minor' => 0,
            'notes' => null, 'terms' => 'Net 30', 'quote_number' => 'Q-2026-0003',
            'seller' => ['business_name' => 'Chick Service', 'gst_number' => '123456789RT0001', 'qst_number' => '1234567890TQ0001', 'payment_instructions' => 'Virement Interac'],
            'buyer' => ['display_name' => 'Client & Co', 'legal_name' => null, 'city' => 'Montréal', 'region' => 'QC', 'country' => 'CA'],
        ], '2027-01-02');
        $html = PrintPage::render($doc, 'abc');
        self::assertStringContainsString('Facture', $html);
        self::assertStringContainsString('TPS 5 %', $html);
        self::assertStringContainsString('TVQ 9,975 %', $html);
        self::assertStringContainsString('123456789RT0001', $html);
        self::assertStringContainsString('1234567890TQ0001', $html);
        self::assertStringContainsString('Client &amp; Co', $html);
        self::assertStringContainsString('Q-2026-0003', $html);
        self::assertStringContainsString('Virement Interac', $html);
        self::assertStringNotContainsString('<script>alert', $html);
        self::assertStringNotContainsString('<i>web', $html);
        self::assertStringContainsString("114,98\u{00A0}$", $html); // 100 + 5 + 9.975 → 9.98
    }
}
