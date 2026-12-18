<?php

declare(strict_types=1);

namespace ChickCRM\Contacts;

use ChickCRM\Core\Input;

/**
 * Validates contact input. Pure PHP so it can be unit tested without WordPress.
 */
final class ContactValidator
{
    public const LANGUAGES = ['en', 'fr'];

    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input, bool $isCreate): array
    {
        $data = [];
        $errors = [];

        Input::string($input, 'first_name', 100, $data, $errors);
        Input::string($input, 'last_name', 100, $data, $errors);
        Input::email($input, 'email', $data, $errors);
        Input::string($input, 'phone', 50, $data, $errors);
        Input::string($input, 'whatsapp', 50, $data, $errors);
        Input::string($input, 'job_title', 150, $data, $errors);
        Input::choice($input, 'preferred_language', self::LANGUAGES, $data, $errors, true);
        Input::longText($input, 'notes', 5000, $data, $errors);

        // A contact needs at least a name or an email to be findable again.
        if ($isCreate && ($data['first_name'] ?? null) === null && ($data['last_name'] ?? null) === null
            && ($data['email'] ?? null) === null) {
            $errors['first_name'] = 'Enter a name or an email address.';
        }

        // Email consent (Canada's anti-spam law, CASL) must record where it came from.
        if (array_key_exists('consent_email', $input)) {
            $consent = filter_var($input['consent_email'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($consent === null) {
                $errors['consent_email'] = 'Must be true or false.';
            } else {
                $data['consent_email'] = $consent ? 1 : 0;
                Input::string($input, 'consent_source', 255, $data, $errors);
                if ($consent && ($data['consent_source'] ?? null) === null) {
                    $errors['consent_source'] = 'Say how and when the contact agreed to receive email.';
                }
                if (!$consent) {
                    $data['consent_source'] = null;
                }
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * Validates the link between a client and a contact.
     *
     * @param array<string, mixed> $input
     * @return array{data: array{role?: string|null, is_primary?: int}, errors: array<string, string>}
     */
    public function validateLink(array $input): array
    {
        $data = [];
        $errors = [];
        Input::string($input, 'role', 100, $data, $errors);
        $out = [];
        if (array_key_exists('role', $data)) {
            $out['role'] = is_string($data['role']) ? $data['role'] : null;
        }
        if (array_key_exists('is_primary', $input)) {
            $primary = filter_var($input['is_primary'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($primary === null) {
                $errors['is_primary'] = 'Must be true or false.';
            } else {
                $out['is_primary'] = $primary ? 1 : 0;
            }
        }

        return ['data' => $out, 'errors' => $errors];
    }
}
