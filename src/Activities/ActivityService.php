<?php

declare(strict_types=1);

namespace ChickCRM\Activities;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Contacts\ContactRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Deals\DealRepository;
use ChickCRM\Projects\ProjectRepository;

/**
 * The timeline: entries people log (notes, calls, meetings) and entries the CRM writes itself
 * when something changes (deal moved, contact added). Entries are never edited, so the timeline
 * stays a faithful record; a mistake is corrected with a new note.
 */
final class ActivityService
{
    public function __construct(
        private readonly ActivityRepository $repository = new ActivityRepository(),
        private readonly ActivityValidator $validator = new ActivityValidator()
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function log(string $subjectType, string $subjectId, array $input): array
    {
        $this->assertSubjectExists($subjectType, $subjectId);
        $result = $this->validator->validate($input);
        if ($result['errors'] !== []) {
            throw new ValidationException($result['errors']);
        }
        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $this->repository->insert($id, $result['data'] + [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'occurred_at' => $now,
            'source' => 'manual',
            'verified_by_integration' => 0,
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
        ]);
        $activity = $this->repository->find($id);
        AuditLog::record('create', 'ccrm_activities', $id, null, $activity);

        return $activity ?? [];
    }

    /**
     * A client's timeline, including entries on its deals.
     *
     * @return list<array<string, mixed>>
     */
    public function clientTimeline(string $clientId, int $limit = 50, ?string $before = null): array
    {
        $this->assertSubjectExists('client', $clientId);
        $subjects = [['client', $clientId]];
        foreach ((new DealRepository())->idsForClient($clientId) as $dealId) {
            $subjects[] = ['deal', $dealId];
        }

        return $this->repository->forSubjects($subjects, $limit, $before);
    }

    /** @return list<array<string, mixed>> */
    public function timeline(string $subjectType, string $subjectId, int $limit = 50, ?string $before = null): array
    {
        $this->assertSubjectExists($subjectType, $subjectId);

        return $this->repository->forSubjects([[$subjectType, $subjectId]], $limit, $before);
    }

    /**
     * Writes an automatic entry. Called by other services after a change they have already audited.
     */
    public static function system(string $subjectType, string $subjectId, string $kind, string $summary): void
    {
        $now = current_time('mysql', true);
        (new ActivityRepository())->insert(Uuid::v7(), [
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'kind' => $kind,
            'summary' => mb_substr($summary, 0, 500),
            'occurred_at' => $now,
            'source' => 'system',
            'verified_by_integration' => 0,
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
        ]);
    }

    private function assertSubjectExists(string $type, string $id): void
    {
        $repository = match ($type) {
            'client' => new ClientRepository(),
            'deal' => new DealRepository(),
            'contact' => new ContactRepository(),
            'project' => new ProjectRepository(),
            default => null,
        };
        if ($repository === null || !Uuid::isValid($id)) {
            throw new NotFoundException();
        }
        $record = $repository->find($id);
        if ($record === null || $record['archived_at'] !== null) {
            throw new NotFoundException();
        }
    }
}
