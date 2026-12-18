<?php

declare(strict_types=1);

namespace ChickCRM\Deals;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Contacts\ContactRepository;
use ChickCRM\Core\Money;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;

/**
 * Business rules for deals: validation, stage moves, closing, and keeping the client's
 * lifecycle stage in step. Every write is audited and stage changes appear on the timeline.
 */
final class DealService
{
    public function __construct(
        private readonly DealRepository $repository = new DealRepository(),
        private readonly DealValidator $validator = new DealValidator(),
        private readonly PipelineRepository $pipelines = new PipelineRepository(),
        private readonly ClientRepository $clients = new ClientRepository()
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $client = is_string($input['client_id'] ?? null) && Uuid::isValid($input['client_id'])
            ? $this->clients->find($input['client_id']) : null;
        // The value is in the client's currency unless another one is given.
        if (!isset($input['currency']) && $client !== null) {
            $input['currency'] = $client['default_currency'];
        }
        $result = $this->validator->validate($input, true);
        $errors = $result['errors'];
        $data = $result['data'];

        if (!isset($errors['client_id']) && ($client === null || $client['archived_at'] !== null)) {
            $errors['client_id'] = 'Client not found.';
        }
        $stage = isset($data['stage_id']) && is_string($data['stage_id'])
            ? $this->pipelines->findStage($data['stage_id'])
            : $this->pipelines->defaultStage();
        if ($stage === null) {
            $errors['stage_id'] = 'Stage not found.';
        }
        $this->checkContact($data, $errors);
        if ($errors !== [] || $stage === null) {
            throw new ValidationException($errors);
        }

        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $data = array_merge($data, [
            'stage_id' => $stage['id'],
            'pipeline_id' => $stage['pipeline_id'],
            'currency' => $data['currency'] ?? 'CAD',
            'position' => $this->repository->nextPosition((string) $stage['id']),
            'closed_at' => $stage['kind'] === 'open' ? null : $now,
            'owner_id' => $data['owner_id'] ?? (get_current_user_id() ?: null),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->repository->insert($id, $data);
        $deal = $this->repository->find($id) ?? [];
        AuditLog::record('create', 'ccrm_deals', $id, null, $deal);
        ActivityService::system('deal', $id, 'deal_created', sprintf(
            'Deal created: %s (%s)%s',
            $deal['title'] ?? '',
            $stage['name'],
            self::valueLabel($deal)
        ));
        $this->syncClientLifecycle((string) $deal['client_id']);

        return $deal;
    }

    /**
     * Edits a deal. A stage change goes through the same rules as move().
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->activeOrFail($id);
        // Changing only the amount keeps the deal's currency.
        if (array_key_exists('value', $input) && !isset($input['currency'])) {
            $input['currency'] = $before['currency'];
        }
        $result = $this->validator->validate($input, false);
        $errors = $result['errors'];
        $data = $result['data'];
        if (isset($data['client_id']) && $data['client_id'] !== $before['client_id']) {
            $errors['client_id'] = 'A deal cannot move to another client. Create a new deal instead.';
        }
        // A new currency without a new amount would silently change what the stored number means.
        if (isset($data['currency']) && $data['currency'] !== $before['currency']
            && !array_key_exists('value_minor', $data) && $before['value_minor'] !== null) {
            $errors['value'] = 'Enter the value again in the new currency.';
        }
        $this->checkContact($data, $errors);
        $newStage = null;
        if (isset($data['stage_id']) && $data['stage_id'] !== $before['stage_id']) {
            $newStage = is_string($data['stage_id']) ? $this->pipelines->findStage($data['stage_id']) : null;
            if ($newStage === null) {
                $errors['stage_id'] = 'Stage not found.';
            }
        }
        unset($data['stage_id']);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $data['updated_at'] = current_time('mysql', true);
        $this->repository->update($id, $data);
        if ($newStage !== null) {
            $this->applyStage($id, $before, $newStage, null);
        }
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('update', 'ccrm_deals', $id, $before, $after);
        if ($newStage === null && ($before['value_minor'] !== $after['value_minor'] || $before['currency'] !== $after['currency'])) {
            ActivityService::system('deal', $id, 'deal_value_changed', sprintf(
                'Value changed%s',
                self::valueLabel($after) !== '' ? ' to ' . trim(self::valueLabel($after), ' ,') : ' (cleared)'
            ));
        }

        return $after;
    }

    /**
     * Moves a deal to a stage (and position within it), e.g. from the board.
     *
     * @return array<string, mixed>
     */
    public function move(string $id, string $stageId, ?int $position, ?string $lostReason = null): array
    {
        $before = $this->activeOrFail($id);
        $stage = $this->pipelines->findStage($stageId);
        if ($stage === null) {
            throw new ValidationException(['stage_id' => 'Stage not found.']);
        }
        if ($lostReason !== null) {
            $lostReason = mb_substr(trim(strip_tags($lostReason)), 0, 255);
        }
        $this->applyStage($id, $before, $stage, $position, $lostReason);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('move', 'ccrm_deals', $id, $before, $after);

        return $after;
    }

    /** @return array<string, mixed> */
    public function archive(string $id): array
    {
        $before = $this->activeOrFail($id);
        $now = current_time('mysql', true);
        $this->repository->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        $after = $this->repository->find($id) ?? [];
        AuditLog::record('archive', 'ccrm_deals', $id, $before, $after);
        $this->syncClientLifecycle((string) $before['client_id']);

        return $after;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $stage
     */
    private function applyStage(string $id, array $before, array $stage, ?int $position, ?string $lostReason = null): void
    {
        $now = current_time('mysql', true);
        $changes = ['updated_at' => $now];
        $stageChanged = $stage['id'] !== $before['stage_id'];
        if ($stageChanged) {
            $changes['stage_id'] = $stage['id'];
            $changes['pipeline_id'] = $stage['pipeline_id'];
            $changes['closed_at'] = $stage['kind'] === 'open' ? null : $now;
            if ($stage['kind'] !== 'lost') {
                $changes['lost_reason'] = null;
            }
        }
        if ($stage['kind'] === 'lost' && $lostReason !== null && $lostReason !== '') {
            $changes['lost_reason'] = $lostReason;
        }
        $this->repository->update($id, $changes);
        $this->repository->reorder($id, (string) $stage['id'], $position ?? PHP_INT_MAX);

        if ($stageChanged) {
            $summary = match ($stage['kind']) {
                'won' => sprintf('Deal won: %s%s', $before['title'], self::valueLabel($before)),
                'lost' => sprintf('Deal lost: %s%s', $before['title'], $lostReason ? ' (' . $lostReason . ')' : ''),
                default => sprintf('Deal moved to %s: %s', $stage['name'], $before['title']),
            };
            ActivityService::system('deal', $id, 'deal_stage_changed', $summary);
            $this->syncClientLifecycle((string) $before['client_id']);
        }
    }

    /** Re-derives the client's lifecycle stage from its deals, unless it was set by hand. */
    private function syncClientLifecycle(string $clientId): void
    {
        $client = $this->clients->find($clientId);
        if ($client === null || $client['lifecycle_override']) {
            return;
        }
        $derived = LifecycleDeriver::derive(
            (string) $client['lifecycle_stage'],
            $this->repository->stageKindsForClient($clientId)
        );
        if ($derived === null || $derived === $client['lifecycle_stage']) {
            return;
        }
        $this->clients->update($clientId, ['lifecycle_stage' => $derived, 'updated_at' => current_time('mysql', true)]);
        AuditLog::record('derive_lifecycle', 'ccrm_clients', $clientId,
            ['lifecycle_stage' => $client['lifecycle_stage']],
            ['lifecycle_stage' => $derived]
        );
        ActivityService::system('client', $clientId, 'lifecycle_changed', sprintf(
            'Stage changed to %s (from deals)',
            ucfirst(str_replace('_', ' ', $derived))
        ));
    }

    /**
     * @param array<string, string|int|null> $data
     * @param array<string, string> $errors
     */
    private function checkContact(array $data, array &$errors): void
    {
        if (isset($data['primary_contact_id']) && is_string($data['primary_contact_id'])
            && !(new ContactRepository())->existsActive($data['primary_contact_id'])) {
            $errors['primary_contact_id'] = 'Contact not found.';
        }
    }

    /** @return array<string, mixed> */
    private function activeOrFail(string $id): array
    {
        $deal = $this->repository->find($id);
        if ($deal === null || $deal['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $deal;
    }

    /** @param array<string, mixed> $deal */
    private static function valueLabel(array $deal): string
    {
        if (!isset($deal['value_minor'])) {
            return '';
        }
        $money = Money::ofMinor((int) $deal['value_minor'], (string) $deal['currency']);

        return ', ' . $money->toDecimalString() . ' ' . $money->currency;
    }
}
