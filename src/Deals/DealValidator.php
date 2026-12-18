<?php

declare(strict_types=1);

namespace ChickCRM\Deals;

use ChickCRM\Core\Input;
use ChickCRM\Core\Money;

/**
 * Validates deal input. Pure PHP so it can be unit tested without WordPress.
 * Money arrives as a decimal string ("4500.00") and leaves as integer minor units.
 */
final class DealValidator
{
    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input, bool $isCreate): array
    {
        $data = [];
        $errors = [];

        Input::string($input, 'title', 200, $data, $errors);
        Input::uuid($input, 'client_id', $data, $errors);
        Input::uuid($input, 'primary_contact_id', $data, $errors, true);
        Input::uuid($input, 'stage_id', $data, $errors);
        Input::choice($input, 'currency', array_keys(Money::DECIMALS), $data, $errors);
        Input::integer($input, 'probability', 0, 100, $data, $errors);
        Input::date($input, 'expected_close', $data, $errors);
        Input::integer($input, 'owner_id', 1, PHP_INT_MAX, $data, $errors);
        Input::string($input, 'lost_reason', 255, $data, $errors);
        Input::longText($input, 'notes', 5000, $data, $errors);

        if ($isCreate) {
            if (($data['title'] ?? null) === null && !isset($errors['title'])) {
                $errors['title'] = 'Give the deal a title.';
            }
            if (!array_key_exists('client_id', $data) && !isset($errors['client_id'])) {
                $errors['client_id'] = 'Choose a client.';
            }
        } elseif (array_key_exists('title', $data) && $data['title'] === null) {
            $errors['title'] = 'Give the deal a title.';
        }

        if (array_key_exists('value', $input)) {
            $raw = Input::text($input['value']);
            if ($raw === null) {
                $data['value_minor'] = null;
            } else {
                $currency = is_string($data['currency'] ?? null) ? (string) $data['currency'] : null;
                if ($currency === null) {
                    $errors['currency'] = 'Choose the currency of the value.';
                } else {
                    try {
                        $money = Money::parse(str_replace([',', ' '], '', $raw), $currency);
                        if ($money->minor < 0) {
                            $errors['value'] = 'The value cannot be negative.';
                        } else {
                            $data['value_minor'] = $money->minor;
                        }
                    } catch (\InvalidArgumentException $e) {
                        $errors['value'] = $e->getMessage();
                    }
                }
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }
}
