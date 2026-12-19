<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

use ChickCRM\Core\Input;
use ChickCRM\Core\Money;

/**
 * Validates project input. Pure PHP so it can be unit tested without WordPress.
 */
final class ProjectValidator
{
    public const STATUSES = ['active', 'on_hold', 'completed', 'cancelled'];
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    /**
     * @param array<string, mixed> $input
     * @return array{data: array<string, string|int|null>, errors: array<string, string>}
     */
    public function validate(array $input, bool $isCreate): array
    {
        $data = [];
        $errors = [];

        Input::string($input, 'name', 200, $data, $errors);
        Input::uuid($input, 'client_id', $data, $errors);
        Input::uuid($input, 'deal_id', $data, $errors, true);
        Input::uuid($input, 'type_id', $data, $errors, true);
        Input::choice($input, 'status', self::STATUSES, $data, $errors);
        Input::string($input, 'stage_key', 50, $data, $errors);
        Input::choice($input, 'priority', self::PRIORITIES, $data, $errors);
        Input::integer($input, 'manager_id', 1, PHP_INT_MAX, $data, $errors);
        Input::date($input, 'start_date', $data, $errors);
        Input::date($input, 'due_date', $data, $errors);
        Input::choice($input, 'currency', array_keys(Money::DECIMALS), $data, $errors);
        Input::longText($input, 'description', 10000, $data, $errors);

        if ($isCreate) {
            if (($data['name'] ?? null) === null && !isset($errors['name'])) {
                $errors['name'] = 'Give the project a name.';
            }
            if (!array_key_exists('client_id', $data) && !isset($errors['client_id'])) {
                $errors['client_id'] = 'Choose a client.';
            }
        } elseif (array_key_exists('name', $data) && $data['name'] === null) {
            $errors['name'] = 'Give the project a name.';
        }

        if (is_string($data['start_date'] ?? null) && is_string($data['due_date'] ?? null)
            && $data['due_date'] < $data['start_date']) {
            $errors['due_date'] = 'The due date is before the start date.';
        }

        if (array_key_exists('budget', $input)) {
            $raw = Input::text($input['budget']);
            if ($raw === null) {
                $data['budget_minor'] = null;
            } elseif (!is_string($data['currency'] ?? null)) {
                $errors['currency'] = 'Choose the currency of the budget.';
            } else {
                try {
                    $money = Money::parse(str_replace([',', ' '], '', $raw), (string) $data['currency']);
                    if ($money->minor < 0) {
                        $errors['budget'] = 'The budget cannot be negative.';
                    } else {
                        $data['budget_minor'] = $money->minor;
                    }
                } catch (\InvalidArgumentException $e) {
                    $errors['budget'] = $e->getMessage();
                }
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }
}
