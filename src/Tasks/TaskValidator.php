<?php

declare(strict_types=1);

namespace ChickCRM\Tasks;

use ChickCRM\Core\Input;

/**
 * Validates task input. Pure PHP so it can be unit tested without WordPress.
 */
final class TaskValidator
{
    public const STATUSES = ['todo', 'in_progress', 'review', 'done'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input, bool $isCreate): array
    {
        $data = [];
        $errors = [];

        Input::string($input, 'title', 255, $data, $errors);
        Input::uuid($input, 'project_id', $data, $errors);
        Input::longText($input, 'description', 10000, $data, $errors);
        Input::choice($input, 'status', self::STATUSES, $data, $errors);
        Input::choice($input, 'priority', self::PRIORITIES, $data, $errors);
        Input::string($input, 'stage_key', 50, $data, $errors);
        Input::integer($input, 'assignee_id', 1, PHP_INT_MAX, $data, $errors);
        Input::date($input, 'due_date', $data, $errors);
        Input::integer($input, 'estimate_min', 1, 60 * 24 * 30, $data, $errors);

        if ($isCreate) {
            if (($data['title'] ?? null) === null && !isset($errors['title'])) {
                $errors['title'] = 'Write what needs doing.';
            }
            if (!array_key_exists('project_id', $data) && !isset($errors['project_id'])) {
                $errors['project_id'] = 'Choose a project.';
            }
        } elseif (array_key_exists('title', $data) && $data['title'] === null) {
            $errors['title'] = 'Write what needs doing.';
        }

        return ['data' => $data, 'errors' => $errors];
    }
}
