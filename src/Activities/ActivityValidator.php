<?php

declare(strict_types=1);

namespace ChickCRM\Activities;

use ChickCRM\Core\Input;

/**
 * Validates timeline entries that people log by hand.
 * Emails and WhatsApp messages are not accepted here: they appear only once an integration
 * confirms them, so the timeline never claims a message was sent when it was not.
 */
final class ActivityValidator
{
    public const MANUAL_KINDS = ['note', 'call', 'meeting'];
    public const SUBJECT_TYPES = ['client', 'deal', 'contact', 'project'];

    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input): array
    {
        $data = [];
        $errors = [];

        $input += ['kind' => 'note'];
        Input::choice($input, 'kind', self::MANUAL_KINDS, $data, $errors);
        Input::string($input, 'summary', 500, $data, $errors);
        Input::longText($input, 'body', 20000, $data, $errors);
        Input::dateTime($input, 'occurred_at', $data, $errors);

        if (($data['summary'] ?? null) === null && !isset($errors['summary'])) {
            $errors['summary'] = 'Write a short summary.';
        }
        if (isset($data['occurred_at']) && is_string($data['occurred_at'])
            && strtotime($data['occurred_at'] . ' UTC') > time() + 86400 * 365) {
            $errors['occurred_at'] = 'That date is too far in the future.';
        }

        return ['data' => $data, 'errors' => $errors];
    }
}
