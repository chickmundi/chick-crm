<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Clients\ClientService;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;

/**
 * Facts with provenance. Nothing an AI found reaches a client record until David accepts it;
 * accepting a fact for a mapped field (phone, email, website…) fills that client field, so the
 * same information never has to be typed twice.
 */
final class FactService
{
    public const SUBJECT_TYPES = ['client'];

    public function __construct(
        private readonly FactRepository $facts = new FactRepository(),
        private readonly ClientRepository $clients = new ClientRepository()
    ) {
    }

    /**
     * Saves a researched fact. Confidence and status come from Provenance rules.
     *
     * @param array{field_key: string, value: string, source_url: ?string, evidence_quote: ?string, inferred: bool, source_type?: string} $fact
     * @return string|null The new fact's id, or null when the same value was already recorded
     */
    public function record(string $subjectType, string $subjectId, array $fact, ?string $runId, ?string $officialUrl): ?string
    {
        if ($this->facts->duplicate($subjectType, $subjectId, $fact['field_key'], $fact['value'])) {
            return null;
        }
        $sourceType = $fact['inferred'] ? 'ai' : ($fact['source_type'] ?? 'web_page');
        $rules = Provenance::classify($sourceType, $fact['source_url'], $officialUrl);
        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $this->facts->insert($id, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'run_id' => $runId,
            'field_key' => $fact['field_key'],
            'value' => $fact['value'],
            'source_type' => $sourceType,
            'source_url' => $fact['source_url'],
            'evidence_quote' => $fact['evidence_quote'],
            'confidence' => $rules['confidence'],
            'status' => $rules['status'],
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    /**
     * An answer from the client's discovery form. It goes to the review queue (high confidence)
     * rather than straight onto the client record: the form is reachable by anyone holding the
     * link, so David confirms before anything changes.
     *
     * @return string|null The new fact's id, or null when the same value is already on file.
     */
    public function recordFromClient(string $clientId, string $field, string $value, string $note): ?string
    {
        if ($this->facts->duplicate('client', $clientId, $field, $value)) {
            return null;
        }
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->facts->insert($id, [
            'subject_type' => 'client',
            'subject_id' => $clientId,
            'field_key' => $field,
            'value' => $value,
            'source_type' => 'wizard',
            'source_url' => null,
            'evidence_quote' => mb_substr($note, 0, 1000),
            'confidence' => 'high',
            'status' => 'unverified',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $id;
    }

    /**
     * A fact David enters himself: verified straight away and applied to the client.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addManual(array $input): array
    {
        $subjectType = is_string($input['subject_type'] ?? null) ? $input['subject_type'] : 'client';
        $subjectId = is_string($input['subject_id'] ?? null) ? strtolower($input['subject_id']) : '';
        $field = is_string($input['field_key'] ?? null) ? $input['field_key'] : '';
        $errors = [];
        if (!in_array($subjectType, self::SUBJECT_TYPES, true) || !Uuid::isValid($subjectId) || !self::clientActive($this->clients->find($subjectId))) {
            $errors['subject_id'] = 'Client not found.';
        }
        [$value, $error] = FactFields::normalize($field, is_scalar($input['value'] ?? null) ? (string) $input['value'] : '');
        if ($value === null) {
            $errors[FactFields::exists($field) ? 'value' : 'field_key'] = (string) $error;
        }
        $sourceUrl = is_string($input['source_url'] ?? null) && $input['source_url'] !== '' ? FactFields::normalizeUrl($input['source_url']) : null;
        if (isset($input['source_url']) && $input['source_url'] !== '' && $sourceUrl === null) {
            $errors['source_url'] = 'Not a web address.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->facts->insert($id, [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'field_key' => $field,
            'value' => (string) $value,
            'source_type' => 'user',
            'source_url' => $sourceUrl,
            'evidence_quote' => is_string($input['evidence_quote'] ?? null) ? mb_substr(sanitize_textarea_field($input['evidence_quote']), 0, 1000) : null,
            'confidence' => 'high',
            'status' => 'unverified',
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->accept($id);
    }

    /** @return array<string, mixed> */
    public function accept(string $id): array
    {
        $fact = $this->findOrFail($id);
        if ($fact['superseded_by'] !== null) {
            throw new ValidationException(['status' => 'This fact was replaced by a newer one.']);
        }
        $field = FactFields::get((string) $fact['field_key']);
        $now = current_time('mysql', true);

        // Apply to the client first, so a value the client record refuses leaves the fact unaccepted.
        if (isset($field['client']) && $fact['subject_type'] === 'client') {
            (new ClientService())->update((string) $fact['subject_id'], [$field['client'] => $fact['value']]);
        }
        if ($field !== null && !$field['multi']) {
            foreach ($this->facts->verified((string) $fact['subject_type'], (string) $fact['subject_id'], (string) $fact['field_key']) as $old) {
                if ($old['id'] !== $id) {
                    $this->facts->update((string) $old['id'], ['superseded_by' => $id, 'updated_at' => $now]);
                }
            }
        }
        $this->facts->update($id, ['status' => 'verified', 'accepted_by' => get_current_user_id() ?: null, 'accepted_at' => $now, 'updated_at' => $now]);

        return $this->audited('fact_accepted', $fact);
    }

    /** @return array<string, mixed> */
    public function setStatus(string $id, string $status): array
    {
        if (!in_array($status, ['rejected', 'needs_confirmation', 'unverified'], true)) {
            throw new ValidationException(['status' => 'Use accept, reject or needs confirmation.']);
        }
        $fact = $this->findOrFail($id);
        $this->facts->update($id, ['status' => $status, 'accepted_by' => null, 'accepted_at' => null, 'updated_at' => current_time('mysql', true)]);

        return $this->audited('fact_' . $status, $fact);
    }

    /**
     * David corrects a value: the correction becomes a new, accepted fact that names the old one,
     * and the old fact stays in history as superseded.
     *
     * @return array<string, mixed>
     */
    public function correct(string $id, string $value): array
    {
        $fact = $this->findOrFail($id);
        [$normalized, $error] = FactFields::normalize((string) $fact['field_key'], $value);
        if ($normalized === null) {
            throw new ValidationException(['value' => (string) $error]);
        }
        $user = wp_get_current_user();
        $newId = Uuid::v7();
        $now = current_time('mysql', true);
        $this->facts->insert($newId, [
            'subject_type' => $fact['subject_type'],
            'subject_id' => $fact['subject_id'],
            'run_id' => $fact['run_id'],
            'field_key' => $fact['field_key'],
            'value' => $normalized,
            'source_type' => 'user',
            'source_url' => $fact['source_url'],
            'evidence_quote' => sprintf('Corrected by %s. Research had: %s', $user->display_name ?: 'a user', mb_substr((string) $fact['value'], 0, 500)),
            'confidence' => 'high',
            'status' => 'unverified',
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->facts->update($id, ['superseded_by' => $newId, 'updated_at' => $now]);

        return $this->accept($newId);
    }

    /**
     * Accepts several facts at once (e.g. every high-confidence fact of a run). Facts the client
     * record refuses are reported, not forced.
     *
     * @param list<string> $ids
     * @return array{accepted: int, failed: array<string, string>}
     */
    public function acceptMany(array $ids): array
    {
        $accepted = 0;
        $failed = [];
        foreach (array_slice(array_unique($ids), 0, 500) as $id) {
            try {
                $this->accept($id);
                $accepted++;
            } catch (ValidationException $e) {
                $failed[$id] = $e->getMessage() . ' ' . implode(' ', $e->errors);
            } catch (NotFoundException) {
                $failed[$id] = 'Not found.';
            }
        }

        return ['accepted' => $accepted, 'failed' => $failed];
    }

    /** @return array<string, mixed> */
    private function findOrFail(string $id): array
    {
        $fact = $this->facts->find($id);
        if ($fact === null) {
            throw new NotFoundException();
        }

        return $fact;
    }

    /**
     * @param array<string, mixed> $before
     * @return array<string, mixed>
     */
    private function audited(string $action, array $before): array
    {
        $after = $this->facts->find((string) $before['id']) ?? [];
        AuditLog::record($action, 'ccrm_facts', (string) $before['id'], $before, $after);

        return $after;
    }

    /** @param array<string, mixed>|null $client */
    private static function clientActive(?array $client): bool
    {
        return $client !== null && $client['archived_at'] === null;
    }
}
