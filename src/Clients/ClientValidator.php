<?php

declare(strict_types=1);

namespace ChickCRM\Clients;

use ChickCRM\Core\Money;

/**
 * Validates and normalises client input. Pure PHP so it can be unit tested without WordPress.
 */
final class ClientValidator
{
    public const LIFECYCLE_STAGES = [
        'new_lead', 'researching', 'contacted', 'discovery', 'proposal_sent', 'negotiation',
        'won', 'onboarding', 'active_project', 'awaiting_client', 'completed', 'maintenance',
        'lost_archived',
    ];

    public const LANGUAGES = ['en', 'fr'];

    /** Field => max length. */
    private const TEXT_FIELDS = [
        'display_name' => 200,
        'legal_name' => 200,
        'industry' => 100,
        'phone' => 50,
        'address_line' => 255,
        'city' => 100,
        'region' => 100,
        'lead_source' => 100,
        'lost_reason' => 255,
        'description' => 5000,
    ];

    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input, bool $isCreate): array
    {
        $data = [];
        $errors = [];

        foreach (self::TEXT_FIELDS as $field => $max) {
            if (!array_key_exists($field, $input)) {
                continue;
            }
            $value = $this->text($input[$field]);
            if ($value !== null && mb_strlen($value) > $max) {
                $errors[$field] = sprintf('Must be %d characters or fewer.', $max);
                continue;
            }
            $data[$field] = $value;
        }

        if ($isCreate && ($data['display_name'] ?? null) === null) {
            $errors['display_name'] = 'Business name is required.';
        }
        if (array_key_exists('display_name', $data) && $data['display_name'] === null) {
            $errors['display_name'] = 'Business name is required.';
        }

        if (array_key_exists('email', $input)) {
            $email = $this->text($input['email']);
            if ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                $errors['email'] = 'Enter a valid email address.';
            } else {
                $data['email'] = $email !== null ? strtolower($email) : null;
            }
        }

        if (array_key_exists('website_url', $input)) {
            $url = $this->text($input['website_url']);
            if ($url !== null && !preg_match('#^https?://#i', $url)) {
                $url = 'https://' . $url;
            }
            if ($url !== null && filter_var($url, FILTER_VALIDATE_URL) === false) {
                $errors['website_url'] = 'Enter a valid website address.';
            } else {
                $data['website_url'] = $url;
            }
        }

        if (array_key_exists('country', $input)) {
            $country = $this->text($input['country']);
            if ($country !== null && preg_match('/^[A-Za-z]{2}$/', $country) !== 1) {
                $errors['country'] = 'Use a two-letter country code, such as CA.';
            } else {
                $data['country'] = $country !== null ? strtoupper($country) : null;
            }
        }

        $this->choice($input, 'lifecycle_stage', self::LIFECYCLE_STAGES, $data, $errors);
        $this->choice($input, 'preferred_language', self::LANGUAGES, $data, $errors);
        $this->choice($input, 'default_currency', array_keys(Money::DECIMALS), $data, $errors);

        if (array_key_exists('account_manager_id', $input)) {
            $id = $input['account_manager_id'];
            if ($id === null || $id === '') {
                $data['account_manager_id'] = null;
            } elseif (is_numeric($id) && (int) $id > 0) {
                $data['account_manager_id'] = (int) $id;
            } else {
                $errors['account_manager_id'] = 'Invalid user.';
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    private function text(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $allowed
     * @param array<string, string|int|null> $data
     * @param array<string, string> $errors
     */
    private function choice(array $input, string $field, array $allowed, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = $this->text($input[$field]);
        if ($field === 'default_currency' && $value !== null) {
            $value = strtoupper($value);
        }
        if ($value === null || !in_array($value, $allowed, true)) {
            $errors[$field] = 'Choose one of: ' . implode(', ', $allowed) . '.';
            return;
        }
        $data[$field] = $value;
    }
}
