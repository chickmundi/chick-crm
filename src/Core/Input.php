<?php

declare(strict_types=1);

namespace ChickCRM\Core;

/**
 * Small, pure helpers that validators share. They read one field from untrusted input,
 * normalise it, and either set $data[$field] or $errors[$field]. Absent fields are left alone,
 * so the same validator serves create (all fields) and partial update (only sent fields).
 *
 * @phpstan-type Data array<string, string|int|null>
 * @phpstan-type Errors array<string, string>
 */
final class Input
{
    /** Trimmed text without tags, or null when empty or not a scalar. */
    public static function text(mixed $value): ?string
    {
        if ($value === null || !is_scalar($value)) {
            return null;
        }
        $value = trim(strip_tags((string) $value));

        return $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function string(array $input, string $field, int $max, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value !== null && mb_strlen($value) > $max) {
            $errors[$field] = sprintf('Must be %d characters or fewer.', $max);
            return;
        }
        $data[$field] = $value;
    }

    /**
     * Multi-line text: keeps line breaks, strips tags.
     *
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function longText(array $input, string $field, int $max, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $raw = $input[$field];
        $value = is_scalar($raw) ? trim(strip_tags((string) $raw)) : '';
        if (mb_strlen($value) > $max) {
            $errors[$field] = sprintf('Must be %d characters or fewer.', $max);
            return;
        }
        $data[$field] = $value === '' ? null : $value;
    }

    /**
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function email(array $input, string $field, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value !== null && (mb_strlen($value) > 200 || filter_var($value, FILTER_VALIDATE_EMAIL) === false)) {
            $errors[$field] = 'Enter a valid email address.';
            return;
        }
        $data[$field] = $value !== null ? strtolower($value) : null;
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string> $allowed
     * @param Data $data
     * @param Errors $errors
     */
    public static function choice(
        array $input,
        string $field,
        array $allowed,
        array &$data,
        array &$errors,
        bool $nullable = false
    ): void {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value === null && $nullable) {
            $data[$field] = null;
            return;
        }
        if ($value === null || !in_array($value, $allowed, true)) {
            $errors[$field] = 'Choose one of: ' . implode(', ', $allowed) . '.';
            return;
        }
        $data[$field] = $value;
    }

    /**
     * A UUID reference to another record (existence is checked by the service).
     *
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function uuid(array $input, string $field, array &$data, array &$errors, bool $nullable = false): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value === null && $nullable) {
            $data[$field] = null;
            return;
        }
        if ($value === null || !Uuid::isValid($value)) {
            $errors[$field] = 'Invalid reference.';
            return;
        }
        $data[$field] = strtolower($value);
    }

    /**
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function integer(
        array $input,
        string $field,
        int $min,
        int $max,
        array &$data,
        array &$errors,
        bool $nullable = true
    ): void {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = $input[$field];
        if (($value === null || $value === '') && $nullable) {
            $data[$field] = null;
            return;
        }
        if (!is_int($value) && !(is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1)) {
            $errors[$field] = 'Enter a whole number.';
            return;
        }
        $int = (int) $value;
        if ($int < $min || $int > $max) {
            $errors[$field] = sprintf('Must be between %d and %d.', $min, $max);
            return;
        }
        $data[$field] = $int;
    }

    /**
     * A calendar date, YYYY-MM-DD.
     *
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function date(array $input, string $field, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value === null) {
            $data[$field] = null;
            return;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            $errors[$field] = 'Use a date like 2027-01-31.';
            return;
        }
        $data[$field] = $value;
    }

    /**
     * A moment in time from ISO 8601 (with or without offset), stored as UTC "Y-m-d H:i:s".
     *
     * @param array<string, mixed> $input
     * @param Data $data
     * @param Errors $errors
     */
    public static function dateTime(array $input, string $field, array &$data, array &$errors): void
    {
        if (!array_key_exists($field, $input)) {
            return;
        }
        $value = self::text($input[$field]);
        if ($value === null) {
            $data[$field] = null;
            return;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value) !== 1) {
            $errors[$field] = 'Use a date and time like 2027-01-31T14:30:00Z.';
            return;
        }
        try {
            $moment = new \DateTimeImmutable($value, new \DateTimeZone('UTC'));
        } catch (\Exception) {
            $errors[$field] = 'Use a date and time like 2027-01-31T14:30:00Z.';
            return;
        }
        $data[$field] = $moment->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
