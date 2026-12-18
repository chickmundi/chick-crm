<?php

declare(strict_types=1);

namespace ChickCRM\Clients;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;

/**
 * Business rules for clients. Every write is validated and audited here.
 */
final class ClientService
{
    public function __construct(
        private readonly ClientRepository $repository = new ClientRepository(),
        private readonly ClientValidator $validator = new ClientValidator()
    ) {
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $result = $this->validator->validate($input, true);
        if ($result['errors'] !== []) {
            throw new ValidationException($result['errors']);
        }

        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $data = $result['data'] + [
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        // Manually chosen stage on create counts as an override of the derived stage.
        $data['lifecycle_override'] = array_key_exists('lifecycle_stage', $result['data']) ? 1 : 0;

        $this->repository->insert($id, $data);
        $client = $this->repository->find($id);
        AuditLog::record('create', 'ccrm_clients', $id, null, $client);
        ActivityService::system('client', $id, 'client_created', 'Client created');

        return $client ?? [];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->repository->find($id);
        if ($before === null) {
            throw new NotFoundException();
        }

        $result = $this->validator->validate($input, false);
        if ($result['errors'] !== []) {
            throw new ValidationException($result['errors']);
        }

        $data = $result['data'];
        if (array_key_exists('lifecycle_stage', $data)) {
            $data['lifecycle_override'] = 1;
        }
        $data['updated_at'] = current_time('mysql', true);

        $this->repository->update($id, $data);
        $after = $this->repository->find($id);
        AuditLog::record('update', 'ccrm_clients', $id, $before, $after);
        if ($after !== null && $after['lifecycle_stage'] !== $before['lifecycle_stage']) {
            ActivityService::system('client', $id, 'lifecycle_changed', sprintf(
                'Stage set to %s',
                ucfirst(str_replace('_', ' ', (string) $after['lifecycle_stage']))
            ));
        }

        return $after ?? [];
    }

    /**
     * Soft delete: the record and its history stay, hidden from lists.
     *
     * @return array<string, mixed>
     */
    public function archive(string $id): array
    {
        $before = $this->repository->find($id);
        if ($before === null) {
            throw new NotFoundException();
        }
        $now = current_time('mysql', true);
        $this->repository->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        $after = $this->repository->find($id);
        AuditLog::record('archive', 'ccrm_clients', $id, $before, $after);

        return $after ?? [];
    }
}
