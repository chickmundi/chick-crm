<?php

declare(strict_types=1);

namespace ChickCRM\Finance;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\Input;
use ChickCRM\Core\ValidationException;

/**
 * The agency's own details printed on quotes and invoices, and numbering and payment defaults.
 * Nothing here is secret (tax registration numbers are printed on every invoice).
 */
final class FinanceSettings
{
    private const OPTION = 'ccrm_finance_settings';

    public const DEFAULTS = [
        'business_name' => '',
        'address' => '',
        'email' => '',
        'phone' => '',
        'website' => '',
        'gst_number' => '',
        'qst_number' => '',
        'payment_instructions' => '',
        'terms' => '',
        'payment_terms_days' => 30,
        'quote_valid_days' => 30,
        'quote_prefix' => 'Q',
        'invoice_prefix' => 'INV',
        'default_tax_code' => 'none',
    ];

    /** @return array<string, string|int> */
    public static function get(): array
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? array_intersect_key($saved, self::DEFAULTS) : [];

        return array_merge(self::DEFAULTS, $saved);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, string|int>
     */
    public static function update(array $input): array
    {
        $before = self::get();
        $data = [];
        $errors = [];
        Input::string($input, 'business_name', 200, $data, $errors);
        Input::longText($input, 'address', 500, $data, $errors);
        Input::email($input, 'email', $data, $errors);
        Input::string($input, 'phone', 50, $data, $errors);
        Input::string($input, 'website', 200, $data, $errors);
        Input::string($input, 'gst_number', 30, $data, $errors);
        Input::string($input, 'qst_number', 30, $data, $errors);
        Input::longText($input, 'payment_instructions', 1000, $data, $errors);
        Input::longText($input, 'terms', 2000, $data, $errors);
        Input::integer($input, 'payment_terms_days', 0, 365, $data, $errors, false);
        Input::integer($input, 'quote_valid_days', 1, 365, $data, $errors, false);
        Input::choice($input, 'default_tax_code', Taxes::codes(), $data, $errors);
        foreach (['quote_prefix', 'invoice_prefix'] as $field) {
            if (array_key_exists($field, $input)) {
                $value = is_string($input[$field]) ? strtoupper(trim($input[$field])) : '';
                if (preg_match('/^[A-Z0-9][A-Z0-9-]{0,9}$/', $value) !== 1) {
                    $errors[$field] = 'Use 1 to 10 letters, digits or dashes.';
                } else {
                    $data[$field] = $value;
                }
            }
        }
        $quotePrefix = $data['quote_prefix'] ?? $before['quote_prefix'];
        $invoicePrefix = $data['invoice_prefix'] ?? $before['invoice_prefix'];
        if ($quotePrefix === $invoicePrefix) {
            $errors['invoice_prefix'] = 'Quotes and invoices need different prefixes.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $after = array_merge($before, array_map(static fn ($v) => $v ?? '', $data));
        update_option(self::OPTION, $after, false);
        AuditLog::record('update', 'ccrm_finance_settings', null, $before, $after);

        return $after;
    }
}
