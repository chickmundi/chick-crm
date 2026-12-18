<?php

declare(strict_types=1);

namespace ChickCRM\Contacts;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;

/**
 * Business rules for contacts and their links to clients. Every write is validated and audited.
 */
final class ContactService
{
    public function __construct(
        private readonly ContactRepository $repository = new ContactRepository(),
        private readonly ContactValidator $validator = new ContactValidator(),
        private readonly ClientRepository $clients = new ClientRepository()
    ) {
    }

    /**
     * Creates a contact, optionally linked to a client in the same step.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function create(array $input): array
    {
        $result = $this->validator->validate($input, true);
        $link = $this->validator->validateLink($input);
        $errors = $result['errors'] + $link['errors'];

        $clientId = null;
        if (isset($input['client_id']) && $input['client_id'] !== '') {
            $clientId = is_string($input['client_id']) ? strtolower(trim($input['client_id'])) : '';
            if (!$this->clientExists($clientId)) {
                $errors['client_id'] = 'Client not found.';
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = current_time('mysql', true);
        $id = Uuid::v7();
        $data = $result['data'] + [
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (($data['consent_email'] ?? 0) === 1) {
            $data['consent_at'] = $now;
        }
        $this->repository->insert($id, $data);
        $contact = $this->repository->find($id);
        AuditLog::record('create', 'ccrm_contacts', $id, null, $contact);

        if ($clientId !== null) {
            $this->repository->saveLink($clientId, $id, $link['data']);
            AuditLog::record('link_contact', 'ccrm_clients', $clientId, null, ['contact_id' => $id] + $link['data']);
            ActivityService::system('client', $clientId, 'contact_added', sprintf('Contact added: %s', self::label($contact ?? [])));
        }

        return $contact ?? [];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $before = $this->repository->find($id);
        if ($before === null || $before['archived_at'] !== null) {
            throw new NotFoundException();
        }
        $result = $this->validator->validate($input, false);
        if ($result['errors'] !== []) {
            throw new ValidationException($result['errors']);
        }
        $data = $result['data'];
        $now = current_time('mysql', true);
        if (array_key_exists('consent_email', $data)) {
            $wasConsented = (bool) $before['consent_email'];
            if ($data['consent_email'] === 1 && !$wasConsented) {
                $data['consent_at'] = $now;
            } elseif ($data['consent_email'] === 0) {
                $data['consent_at'] = null;
            }
        }
        if (($before['first_name'] ?? null) === null && ($before['last_name'] ?? null) === null
            && array_key_exists('email', $data) && $data['email'] === null
            && !isset($data['first_name']) && !isset($data['last_name'])) {
            throw new ValidationException(['email' => 'A contact without a name needs an email address.']);
        }
        $data['updated_at'] = $now;
        $this->repository->update($id, $data);
        $after = $this->repository->find($id);
        AuditLog::record('update', 'ccrm_contacts', $id, $before, $after);

        return $after ?? [];
    }

    /** @return array<string, mixed> */
    public function archive(string $id): array
    {
        $before = $this->repository->find($id);
        if ($before === null || $before['archived_at'] !== null) {
            throw new NotFoundException();
        }
        $now = current_time('mysql', true);
        $this->repository->update($id, ['archived_at' => $now, 'updated_at' => $now]);
        $after = $this->repository->find($id);
        AuditLog::record('archive', 'ccrm_contacts', $id, $before, $after);

        return $after ?? [];
    }

    /**
     * Links an existing contact to a client, or updates the link's role / primary flag.
     *
     * @param array<string, mixed> $input
     * @return array{role: string|null, is_primary: bool}
     */
    public function link(string $clientId, string $contactId, array $input): array
    {
        if (!$this->clientExists($clientId) || !$this->repository->existsActive($contactId)) {
            throw new NotFoundException();
        }
        $link = $this->validator->validateLink($input);
        if ($link['errors'] !== []) {
            throw new ValidationException($link['errors']);
        }
        $before = $this->repository->findLink($clientId, $contactId);
        $this->repository->saveLink($clientId, $contactId, $link['data']);
        $after = $this->repository->findLink($clientId, $contactId) ?? ['role' => null, 'is_primary' => false];
        AuditLog::record(
            $before === null ? 'link_contact' : 'update_contact_link',
            'ccrm_clients',
            $clientId,
            $before !== null ? ['contact_id' => $contactId] + $before : null,
            ['contact_id' => $contactId] + $after
        );
        if ($before === null) {
            $contact = $this->repository->find($contactId) ?? [];
            ActivityService::system('client', $clientId, 'contact_added', sprintf('Contact added: %s', self::label($contact)));
        }

        return $after;
    }

    public function unlink(string $clientId, string $contactId): void
    {
        $before = $this->repository->findLink($clientId, $contactId);
        if ($before === null) {
            throw new NotFoundException();
        }
        $this->repository->deleteLink($clientId, $contactId);
        AuditLog::record('unlink_contact', 'ccrm_clients', $clientId, ['contact_id' => $contactId] + $before, null);
        $contact = $this->repository->find($contactId) ?? [];
        ActivityService::system('client', $clientId, 'contact_removed', sprintf('Contact removed: %s', self::label($contact)));
    }

    private function clientExists(string $clientId): bool
    {
        if (!Uuid::isValid($clientId)) {
            return false;
        }
        $client = $this->clients->find($clientId);

        return $client !== null && $client['archived_at'] === null;
    }

    /** @param array<string, mixed> $contact */
    public static function label(array $contact): string
    {
        $name = trim(((string) ($contact['first_name'] ?? '')) . ' ' . ((string) ($contact['last_name'] ?? '')));

        return $name !== '' ? $name : (string) ($contact['email'] ?? 'unnamed contact');
    }
}
