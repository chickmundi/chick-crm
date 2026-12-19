<?php

declare(strict_types=1);

namespace ChickCRM\Prompts;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Projects\ProjectRepository;
use ChickCRM\Research\CompetitorRepository;
use ChickCRM\Research\FactRepository;
use ChickCRM\Website\AuditRepository;

/**
 * Versioned WordPress build prompts. A draft is built from the latest data; each section knows
 * the data it came from, so when facts change the CRM marks it out of date and can rebuild just
 * that section. Final versions never change (copy to a new draft to keep working).
 */
final class PromptService
{
    private const MAX_BODY = 20000;

    public function __construct(
        private readonly PromptRepository $prompts = new PromptRepository(),
        private readonly ClientRepository $clients = new ClientRepository(),
        private readonly FactRepository $facts = new FactRepository(),
        private readonly AuditRepository $audits = new AuditRepository(),
        private readonly CompetitorRepository $competitors = new CompetitorRepository(),
        private readonly ProjectRepository $projects = new ProjectRepository()
    ) {
    }

    /**
     * @param array<string, mixed> $input project_id?
     * @return array<string, mixed>
     */
    public function generate(string $clientId, array $input): array
    {
        $client = $this->activeClient($clientId);
        $projectId = null;
        if (isset($input['project_id']) && $input['project_id'] !== null && $input['project_id'] !== '') {
            $project = is_string($input['project_id']) ? $this->projects->find(strtolower($input['project_id'])) : null;
            if ($project === null || $project['client_id'] !== $clientId) {
                throw new ValidationException(['project_id' => 'Project not found for this client.']);
            }
            $projectId = (string) $project['id'];
        }
        $sections = PromptBuilder::build($this->context($client, $projectId));
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $version = $this->prompts->nextVersion($clientId);
        $this->prompts->insert($id, [
            'client_id' => $clientId,
            'project_id' => $projectId,
            'version' => $version,
            'title' => mb_substr('WordPress build prompt: ' . (string) $client['display_name'], 0, 200),
            'status' => 'draft',
            'sections' => (string) wp_json_encode($sections),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        AuditLog::record('create', 'ccrm_build_prompts', $id, null, ['client_id' => $clientId, 'version' => $version]);
        ActivityService::system('client', $clientId, 'prompt_drafted', sprintf('WordPress build prompt version %d drafted', $version));

        return $this->get($id);
    }

    /** @return list<array<string, mixed>> */
    public function list(?string $clientId): array
    {
        if ($clientId !== null) {
            $this->activeClient($clientId);
        }

        return $this->prompts->listing($clientId);
    }

    /**
     * The prompt with its full text and which sections are out of date.
     *
     * @return array<string, mixed>
     */
    public function get(string $id): array
    {
        $prompt = $this->active($id);
        $client = $this->clients->find((string) $prompt['client_id']);
        $stale = [];
        if ($client !== null && $client['archived_at'] === null) {
            $fresh = array_column(PromptBuilder::build($this->context($client, $prompt['project_id'])), 'input_hash', 'key');
            foreach ($prompt['sections'] as $s) {
                if (isset($fresh[$s['key']]) && ($s['input_hash'] ?? '') !== $fresh[$s['key']]) {
                    $stale[] = (string) $s['key'];
                }
            }
        }
        $prompt['client_name'] = $client['display_name'] ?? null;
        $prompt['stale'] = $stale;
        $prompt['facts_to_review'] = count($this->facts->forSubject('client', (string) $prompt['client_id'], ['unverified', 'needs_confirmation', 'ai_assumption']));
        $prompt['full_text'] = PromptBuilder::assemble((string) ($client['display_name'] ?? ''), $prompt['sections']);

        return $prompt;
    }

    /**
     * @param array<string, mixed> $input sections: list<{key, body}>
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $prompt = $this->draft($id);
        if (!is_array($input['sections'] ?? null)) {
            throw new ValidationException(['sections' => 'Send the sections to save.']);
        }
        $sections = $prompt['sections'];
        $byKey = array_flip(array_map(static fn (array $s): string => (string) $s['key'], $sections));
        $errors = [];
        foreach ($input['sections'] as $edit) {
            $key = is_array($edit) && is_string($edit['key'] ?? null) ? $edit['key'] : '';
            if (!isset($byKey[$key])) {
                throw new ValidationException(['sections' => 'Unknown section.']);
            }
            $body = is_string($edit['body'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $edit['body'])) : '';
            $body = preg_replace('/[^\P{C}\n\t]/u', '', $body) ?? '';
            if (mb_strlen($body) > self::MAX_BODY) {
                $errors['section_' . $key] = sprintf('Text must be at most %d characters.', self::MAX_BODY);
                continue;
            }
            $i = $byKey[$key];
            if ($sections[$i]['body'] !== $body) {
                $sections[$i]['body'] = $body;
                $sections[$i]['edited'] = true;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->prompts->update($id, ['sections' => (string) wp_json_encode($sections), 'updated_at' => current_time('mysql', true)]);
        AuditLog::record('update', 'ccrm_build_prompts', $id, ['sections' => $prompt['sections']], ['sections' => $sections]);

        return $this->get($id);
    }

    /**
     * Rebuilds sections from the latest data: the keys given, or else every out-of-date section
     * that was not edited by hand.
     *
     * @param list<mixed>|null $keys
     * @return array<string, mixed>
     */
    public function refresh(string $id, ?array $keys): array
    {
        $prompt = $this->draft($id);
        if ($keys !== null) {
            $keys = array_values(array_filter($keys, static fn ($k): bool => is_string($k) && in_array($k, PromptBuilder::SECTION_KEYS, true)));
            if ($keys === []) {
                throw new ValidationException(['keys' => 'Choose which sections to rebuild.']);
            }
        } else {
            $current = $this->get($id);
            $edited = array_column(array_filter($prompt['sections'], static fn (array $s): bool => !empty($s['edited'])), 'key');
            $keys = array_values(array_diff($current['stale'], $edited));
        }
        if ($keys !== []) {
            $client = $this->activeClient((string) $prompt['client_id']);
            $fresh = array_column(PromptBuilder::build($this->context($client, $prompt['project_id']), $keys), null, 'key');
            $sections = $prompt['sections'];
            foreach ($sections as $i => $s) {
                if (isset($fresh[$s['key']])) {
                    $sections[$i] = $fresh[$s['key']];
                }
            }
            $this->prompts->update($id, ['sections' => (string) wp_json_encode($sections), 'updated_at' => current_time('mysql', true)]);
            AuditLog::record('refresh', 'ccrm_build_prompts', $id, null, ['rebuilt' => $keys]);
        }

        return $this->get($id) + ['rebuilt' => $keys];
    }

    /** @return array<string, mixed> */
    public function finalize(string $id): array
    {
        $prompt = $this->draft($id);
        $now = current_time('mysql', true);
        $this->prompts->update($id, ['status' => 'final', 'finalized_at' => $now, 'finalized_by' => get_current_user_id() ?: null, 'updated_at' => $now]);
        AuditLog::record('finalize', 'ccrm_build_prompts', $id, ['status' => 'draft'], ['status' => 'final', 'version' => $prompt['version']]);

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function copy(string $id): array
    {
        $source = $this->active($id);
        $clientId = (string) $source['client_id'];
        $this->activeClient($clientId);
        $newId = Uuid::v7();
        $now = current_time('mysql', true);
        $version = $this->prompts->nextVersion($clientId);
        $this->prompts->insert($newId, [
            'client_id' => $clientId,
            'project_id' => $source['project_id'],
            'version' => $version,
            'title' => (string) $source['title'],
            'status' => 'draft',
            'sections' => (string) wp_json_encode($source['sections']),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        AuditLog::record('copy', 'ccrm_build_prompts', $newId, ['from' => $id], ['version' => $version]);

        return $this->get($newId);
    }

    public function archive(string $id): void
    {
        $this->draft($id);
        $this->prompts->update($id, ['archived_at' => current_time('mysql', true)]);
        AuditLog::record('archive', 'ccrm_build_prompts', $id, null, null);
    }

    /** @return array<string, mixed>|null The client's newest prompt (final first), for Claude. */
    public function latestFor(string $clientId): ?array
    {
        $prompt = $this->prompts->latestFor($clientId);

        return $prompt !== null ? $this->get((string) $prompt['id']) : null;
    }

    /**
     * @param array<string, mixed> $client
     * @return array{client: array<string, mixed>, facts: list<array<string, mixed>>, project: array<string, mixed>|null, checks: array<string, mixed>|null, speed: array<string, mixed>|null, competitors: list<array<string, mixed>>}
     */
    private function context(array $client, ?string $projectId): array
    {
        $clientId = (string) $client['id'];

        return [
            'client' => $client,
            'facts' => $this->facts->forSubject('client', $clientId, ['verified']),
            'project' => $projectId !== null ? $this->projects->find($projectId) : null,
            'checks' => $this->audits->latestForClient($clientId, 'checks'),
            'speed' => $this->audits->latestForClient($clientId, 'mobile'),
            'competitors' => $this->competitors->forClient($clientId),
        ];
    }

    /** @return array<string, mixed> */
    private function activeClient(string $clientId): array
    {
        $client = $this->clients->find($clientId);
        if ($client === null || $client['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $client;
    }

    /** @return array<string, mixed> */
    private function active(string $id): array
    {
        $prompt = $this->prompts->find($id);
        if ($prompt === null || $prompt['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $prompt;
    }

    /** @return array<string, mixed> */
    private function draft(string $id): array
    {
        $prompt = $this->active($id);
        if ($prompt['status'] !== 'draft') {
            throw new ValidationException(['status' => 'This version is final. Copy it to a new draft to change it.']);
        }

        return $prompt;
    }
}
