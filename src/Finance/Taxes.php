<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

/**
 * Canadian sales tax codes. Rates are in thousandths of a percent (5000 = 5%, 9975 = 9.975%).
 * Source: CRA GST/HST rates, in force since 1 April 2025 (Nova Scotia HST 14%), and Revenu Québec
 * (QST 9.975%, charged on the price before GST). Issued documents keep a copy of the rates they
 * used, so a future change here never alters them.
 */
final class Taxes
{
    public const SCALE = 1000;

    /** code => [label, list of [tax key, name, rate]] */
    public const CODES = [
        'none' => ['No tax', []],
        'gst' => ['GST 5% (AB, BC, MB, SK, territories, or outside Quebec without HST)', [['gst', 'GST', 5000]]],
        'gst_qst' => ['GST 5% + QST 9.975% (Quebec)', [['gst', 'GST', 5000], ['qst', 'QST', 9975]]],
        'hst13' => ['HST 13% (Ontario)', [['hst', 'HST', 13000]]],
        'hst14' => ['HST 14% (Nova Scotia)', [['hst', 'HST', 14000]]],
        'hst15' => ['HST 15% (New Brunswick, Newfoundland and Labrador, Prince Edward Island)', [['hst', 'HST', 15000]]],
    ];

    /** French names shown on documents in French. */
    public const NAMES_FR = ['GST' => 'TPS', 'QST' => 'TVQ', 'HST' => 'TVH'];

    /** @return list<string> */
    public static function codes(): array
    {
        return array_keys(self::CODES);
    }

    /** @return list<array{key: string, name: string, rate: int}> */
    public static function components(string $code): array
    {
        return array_map(static fn (array $c): array => ['key' => $c[0], 'name' => $c[1], 'rate' => $c[2]], self::CODES[$code][1] ?? []);
    }

    /** "9.975" for 9975. */
    public static function rateText(int $rate): string
    {
        $text = rtrim(rtrim(sprintf('%d.%03d', intdiv($rate, self::SCALE), $rate % self::SCALE), '0'), '.');

        return $text;
    }

    /** @return list<array{code: string, label: string}> */
    public static function describe(): array
    {
        $out = [];
        foreach (self::CODES as $code => [$label]) {
            $out[] = ['code' => $code, 'label' => $label];
        }

        return $out;
    }
}
