<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Core\Money;
use ChickCRM\Core\ValidationException;
use InvalidArgumentException;

/**
 * Turns submitted lines into clean, priced lines and computes totals with integer arithmetic only.
 * A quantity has at most 2 decimals and is kept in hundredths. Each tax is computed once on the
 * sum of the taxable lines and rounded half away from zero.
 */
final class Calculator
{
    public const MAX_LINES = 100;
    private const MAX_QTY_HUNDREDTHS = 10_000_000; // 100,000 units
    private const MAX_UNIT_MAJOR = 10_000_000_000; // per line, in major units

    /**
     * @param mixed $lines list of {description, quantity, unit_price, taxable}
     * @return list<array{description: string, quantity: string, unit_price: string, unit_price_minor: int, taxable: bool, total_minor: int, total: string}>
     */
    public static function lines(mixed $lines, string $currency): array
    {
        if (!is_array($lines) || !array_is_list($lines)) {
            throw new ValidationException(['lines' => 'Send the lines as a list.']);
        }
        if (count($lines) > self::MAX_LINES) {
            throw new ValidationException(['lines' => sprintf('At most %d lines.', self::MAX_LINES)]);
        }
        $out = [];
        $errors = [];
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            if (!is_array($line)) {
                $errors['lines'] = "Line {$n} is not valid.";
                continue;
            }
            $description = is_scalar($line['description'] ?? null) ? trim(strip_tags(str_replace(["\r\n", "\r"], "\n", (string) $line['description']))) : '';
            $description = preg_replace('/[^\P{C}\n\t]/u', '', $description) ?? '';
            if ($description === '' || mb_strlen($description) > 1000) {
                $errors['line_' . $n] = "Line {$n}: describe the item (up to 1,000 characters).";
                continue;
            }
            $qty = self::quantity($line['quantity'] ?? '1');
            if ($qty === null) {
                $errors['line_' . $n] = "Line {$n}: the quantity must be a number above 0 with at most 2 decimals.";
                continue;
            }
            try {
                $unit = Money::parse(str_replace([' ', ','], ['', '.'], is_scalar($line['unit_price'] ?? null) ? (string) $line['unit_price'] : ''), $currency);
            } catch (InvalidArgumentException $e) {
                $errors['line_' . $n] = "Line {$n}: price: " . $e->getMessage();
                continue;
            }
            if (abs($unit->minor) > self::MAX_UNIT_MAJOR * (10 ** Money::DECIMALS[$currency])) {
                $errors['line_' . $n] = "Line {$n}: the price is too large.";
                continue;
            }
            $total = self::roundDiv($qty * $unit->minor, 100);
            $out[] = [
                'description' => $description,
                'quantity' => self::quantityText($qty),
                'unit_price' => $unit->toDecimalString(),
                'unit_price_minor' => $unit->minor,
                'taxable' => ($line['taxable'] ?? true) !== false,
                'total_minor' => $total,
                'total' => Money::ofMinor($total, $currency)->toDecimalString(),
            ];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $out;
    }

    /**
     * @param list<array{taxable: bool, total_minor: int}> $lines
     * @return array{subtotal_minor: int, tax_minor: int, total_minor: int, taxes: list<array{key: string, name: string, rate: int, rate_text: string, base_minor: int, amount_minor: int}>}
     */
    public static function totals(array $lines, string $taxCode, string $currency): array
    {
        $subtotal = 0;
        $base = 0;
        foreach ($lines as $line) {
            $subtotal += $line['total_minor'];
            if ($line['taxable']) {
                $base += $line['total_minor'];
            }
        }
        $taxes = [];
        $taxTotal = 0;
        foreach (Taxes::components($taxCode) as $c) {
            $amount = Money::ofMinor($base, $currency)->percentage($c['rate'], Taxes::SCALE)->minor;
            $taxTotal += $amount;
            $taxes[] = $c + ['rate_text' => Taxes::rateText($c['rate']), 'base_minor' => $base, 'amount_minor' => $amount];
        }

        return ['subtotal_minor' => $subtotal, 'tax_minor' => $taxTotal, 'total_minor' => $subtotal + $taxTotal, 'taxes' => $taxes];
    }

    /** Quantity in hundredths, or null when invalid. */
    public static function quantity(mixed $value): ?int
    {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.2F', $value), '0'), '.');
        }
        if (!is_string($value) || preg_match('/^(\d+)(?:[.,](\d{1,2}))?$/', trim($value), $m) !== 1) {
            return null;
        }
        $hundredths = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $hundredths > 0 && $hundredths <= self::MAX_QTY_HUNDREDTHS ? $hundredths : null;
    }

    public static function quantityText(int $hundredths): string
    {
        $text = sprintf('%d.%02d', intdiv($hundredths, 100), $hundredths % 100);

        return rtrim(rtrim($text, '0'), '.');
    }

    /** Integer division rounded half away from zero. */
    private static function roundDiv(int $numerator, int $denominator): int
    {
        $q = intdiv($numerator, $denominator);
        $r = $numerator % $denominator;
        if (abs($r) * 2 >= $denominator) {
            $q += $numerator >= 0 ? 1 : -1;
        }

        return $q;
    }
}
