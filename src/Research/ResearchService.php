<?php

declare(strict_types=1);

namespace ChickCRM\Research;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Clients\ClientService;
use ChickCRM\Core\Input;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Website\WebsiteService;

/**
 * "New website project" research runs: start from a business name, pick the right business when
 * several match, import research results as facts for review, and keep a competitor shortlist.
 */
final class ResearchService
{
    public const STATUSES = ['identifying', 'needs_pick', 'researching', 'review', 'completed', 'cancelled'];

    public function __construct(
        private readonly RunRepository $runs = new RunRepository(),
        private readonly CandidateRepository $candidates = new CandidateRepository(),
        private readonly CompetitorRepository $competitors = new CompetitorRepository(),
        private readonly FactService $facts = new FactService(),
        private readonly ClientRepository $clients = new ClientRepository()
    ) {
    }

    /**
     * Starts research for a new or existing client.
     *
     * @param array<string, mixed> $input business_name, location?, website_url?, client_id?
     * @return array<string, mixed>
     */
    public function start(array $input): array
    {
        $data = [];
        $errors = [];
        Input::string($input, 'business_name', 200, $data, $errors);
        Input::string($input, 'location', 200, $data, $errors);
        Input::uuid($input, 'client_id', $data, $errors, true);
        $website = null;
        if (is_string($input['website_url'] ?? null) && trim($input['website_url']) !== '') {
            $candidate = trim($input['website_url']);
            $website = FactFields::normalizeUrl(preg_match('#^https?://#i', $candidate) === 1 ? $candidate : 'https://' . $candidate);
            if ($website === null) {
                $errors['website_url'] = 'Not a web address.';
            }
        }
        $client = isset($data['client_id']) ? $this->clients->find((string) $data['client_id']) : null;
        if (isset($data['client_id']) && ($client === null || $client['archived_at'] !== null)) {
            $errors['client_id'] = 'Client not found.';
        }
        $name = $data['business_name'] ?? ($client['display_name'] ?? null);
        if ($name === null && !isset($errors['business_name'])) {
            $errors['business_name'] = 'Type the business name.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $clientService = new ClientService();
        if ($client === null) {
            $client = $clientService->create(array_filter(['display_name' => $name, 'website_url' => $website]));
            // "Researching" without marking it as set by hand, so deals and projects can move it on later.
            $this->clients->update((string) $client['id'], ['lifecycle_stage' => 'researching', 'updated_at' => current_time('mysql', true)]);
        } elseif ($website !== null && empty($client['website_url'])) {
            $clientService->update((string) $client['id'], ['website_url' => $website]);
        }
        $website ??= !empty($client['website_url']) ? (string) $client['website_url'] : null;

        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->runs->insert($id, [
            'client_id' => (string) $client['id'],
            'query_name' => (string) $name,
            'query_location' => $data['location'] ?? null,
            'website_url' => $website,
            'status' => $website !== null ? 'researching' : 'identifying',
            'mode' => 'manual',
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if ($website !== null) {
            $this->runs->setStep($id, 'identify', 'done', 'Website given when the research started.');
            $this->runs->setStep($id, 'website', 'done', $website);
            (new WebsiteService())->autoStart($id, $website);
        }
        $run = $this->runs->find($id) ?? [];
        AuditLog::record('create', 'ccrm_research_runs', $id, null, $run);
        ActivityService::system('client', (string) $client['id'], 'research_started', sprintf('Research started for "%s"', $name));

        return $this->get($id);
    }

    /** @return array<string, mixed> Run with steps, candidates, the manual prompt and fact counts. */
    public function get(string $id): array
    {
        $run = $this->runs->find($id);
        if ($run === null || $run['archived_at'] !== null) {
            throw new NotFoundException();
        }
        $candidates = $this->candidates->forRun($id);
        $chosen = null;
        foreach ($candidates as $c) {
            if ($c['id'] === $run['chosen_candidate_id']) {
                $chosen = $c;
            }
        }
        $client = $this->clients->find((string) $run['client_id']);
        $run['client_name'] = $client['display_name'] ?? null;
        $run['steps'] = $this->runs->steps($id);
        $run['candidates'] = $candidates;
        $run['prompt'] = ResearchPrompt::build($run, $chosen);

        return $run;
    }

    /**
     * Imports a research answer (manual paste now; Claude through MCP later uses the same checks).
     *
     * @return array<string, mixed> Summary of what was saved and what was skipped, plus the updated run.
     */
    public function import(string $id, string $raw): array
    {
        $run = $this->activeOrFail($id);
        $parsed = ResearchImport::parse($raw);
        $clientId = (string) $run['client_id'];
        $now = current_time('mysql', true);
        $summary = ['facts_added' => 0, 'duplicates' => 0, 'candidates' => 0, 'competitors_added' => 0, 'skipped' => $parsed['skipped']];

        $identified = $run['website_url'] !== null || $run['chosen_candidate_id'] !== null;
        if (!$identified && count($parsed['candidates']) > 1) {
            // Several businesses match: save them for David to pick, and nothing else.
            $this->candidates->deleteForRun($id);
            foreach ($parsed['candidates'] as $c) {
                $this->candidates->insert(Uuid::v7(), $c + ['run_id' => $id, 'created_at' => $now]);
            }
            $this->runs->update($id, ['status' => 'needs_pick', 'updated_at' => $now]);
            $this->runs->setStep($id, 'identify', 'waiting', sprintf('%d possible matches: pick one.', count($parsed['candidates'])));
            $summary['candidates'] = count($parsed['candidates']);
            if ($parsed['facts'] !== [] || $parsed['competitors'] !== []) {
                $summary['skipped'][] = 'Facts and competitors were not saved because the business is not identified yet. Pick it, then run the research again.';
            }
            AuditLog::record('research_import', 'ccrm_research_runs', $id, null, ['candidates' => $summary['candidates']]);

            return $summary + ['run' => $this->get($id)];
        }

        $official = $run['website_url'] ?? $parsed['official_website'];
        if ($run['website_url'] === null && $official !== null) {
            $this->runs->update($id, ['website_url' => $official]);
            $this->runs->setStep($id, 'identify', 'done');
            $this->runs->setStep($id, 'website', 'done', $official);
            (new WebsiteService())->autoStart($id, $official);
        }
        foreach ($parsed['facts'] as $fact) {
            if ($this->facts->record('client', $clientId, $fact, $id, $official)) {
                $summary['facts_added']++;
            } else {
                $summary['duplicates']++;
            }
        }
        foreach ($parsed['competitors'] as $c) {
            if ($this->competitors->existsByName($clientId, $c['name'])) {
                continue;
            }
            $this->competitors->insert(Uuid::v7(), $c + [
                'run_id' => $id, 'client_id' => $clientId, 'status' => 'suggested',
                'created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now,
            ]);
            $summary['competitors_added']++;
        }

        $fields = array_column($parsed['facts'], 'field_key');
        if ($fields !== []) {
            $this->runs->setStep($id, 'extract', 'done', sprintf('%d facts imported.', $summary['facts_added']));
        }
        if (array_filter($fields, static fn (string $f): bool => str_starts_with($f, 'social.')) !== []) {
            $this->runs->setStep($id, 'social', 'done');
        }
        if ($parsed['competitors'] !== []) {
            $this->runs->setStep($id, 'competitors', 'done', sprintf('%d suggested.', count($parsed['competitors'])));
        }
        if ($summary['facts_added'] > 0) {
            $this->runs->setStep($id, 'review', 'waiting', 'Facts are waiting for review.');
        }
        $this->runs->update($id, ['status' => $summary['facts_added'] > 0 ? 'review' : 'researching', 'updated_at' => $now]);
        AuditLog::record('research_import', 'ccrm_research_runs', $id, null, array_diff_key($summary, ['skipped' => true]));
        ActivityService::system('client', $clientId, 'research_imported', sprintf(
            'Research added %d facts and %d competitors for review',
            $summary['facts_added'],
            $summary['competitors_added']
        ));

        return $summary + ['run' => $this->get($id)];
    }

    /**
     * David picks which business is the right one (or types its website instead).
     *
     * @param array<string, mixed> $input candidate_id or website_url
     * @return array<string, mixed>
     */
    public function pick(string $id, array $input): array
    {
        $run = $this->activeOrFail($id);
        $now = current_time('mysql', true);
        $candidate = null;
        if (is_string($input['candidate_id'] ?? null)) {
            foreach ($this->candidates->forRun($id) as $c) {
                if ($c['id'] === strtolower($input['candidate_id'])) {
                    $candidate = $c;
                }
            }
            if ($candidate === null) {
                throw new ValidationException(['candidate_id' => 'Not one of this research\'s matches.']);
            }
        }
        $website = $candidate['website_url'] ?? null;
        if (is_string($input['website_url'] ?? null) && $input['website_url'] !== '') {
            $website = FactFields::normalizeUrl($input['website_url']);
            if ($website === null) {
                throw new ValidationException(['website_url' => 'Not a web address.']);
            }
        }
        if ($candidate === null && $website === null) {
            throw new ValidationException(['candidate_id' => 'Pick a business or type its website.']);
        }
        $this->runs->update($id, [
            'chosen_candidate_id' => $candidate['id'] ?? null,
            'website_url' => $website,
            'status' => 'researching',
            'updated_at' => $now,
        ]);
        $this->runs->setStep($id, 'identify', 'done', $candidate !== null ? 'Picked: ' . $candidate['name'] : 'Website typed in.');
        if ($website !== null) {
            $this->runs->setStep($id, 'website', 'done', $website);
            if ($website !== $run['website_url']) {
                (new WebsiteService())->autoStart($id, $website);
            }
            $client = $this->clients->find((string) $run['client_id']);
            if ($client !== null && empty($client['website_url'])) {
                (new ClientService())->update((string) $client['id'], ['website_url' => $website]);
            }
        }
        AuditLog::record('research_pick', 'ccrm_research_runs', $id, $run, $this->runs->find($id));

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function setStatus(string $id, string $status): array
    {
        if (!in_array($status, ['completed', 'cancelled', 'review', 'researching'], true)) {
            throw new ValidationException(['status' => 'Unknown status.']);
        }
        $run = $this->activeOrFail($id, true);
        $now = current_time('mysql', true);
        $this->runs->update($id, ['status' => $status, 'completed_at' => $status === 'completed' ? $now : null, 'updated_at' => $now]);
        if ($status === 'completed') {
            $this->runs->setStep($id, 'review', 'done');
        }
        AuditLog::record('update', 'ccrm_research_runs', $id, $run, $this->runs->find($id));

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function setCompetitorStatus(string $id, string $status): array
    {
        if (!in_array($status, ['suggested', 'accepted', 'removed'], true)) {
            throw new ValidationException(['status' => 'Use accepted, removed or suggested.']);
        }
        $before = $this->competitors->find($id);
        if ($before === null) {
            throw new NotFoundException();
        }
        $this->competitors->update($id, ['status' => $status, 'updated_at' => current_time('mysql', true)]);
        $after = $this->competitors->find($id) ?? [];
        AuditLog::record('update', 'ccrm_competitors', $id, $before, $after);

        return $after;
    }

    /**
     * David adds a competitor himself.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function addCompetitor(string $clientId, array $input): array
    {
        $data = [];
        $errors = [];
        Input::string($input, 'name', 200, $data, $errors);
        Input::string($input, 'reason', 500, $data, $errors);
        if (($data['name'] ?? null) === null) {
            $errors['name'] = 'Type the competitor\'s name.';
        }
        $website = null;
        if (is_string($input['website_url'] ?? null) && $input['website_url'] !== '') {
            $website = FactFields::normalizeUrl($input['website_url']);
            if ($website === null) {
                $errors['website_url'] = 'Not a web address.';
            }
        }
        if (!self::clientActive($this->clients->find($clientId))) {
            throw new NotFoundException();
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $this->competitors->insert($id, [
            'client_id' => $clientId, 'name' => (string) $data['name'], 'website_url' => $website,
            'reason' => $data['reason'] ?? null, 'status' => 'accepted',
            'created_by' => get_current_user_id() ?: null, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $after = $this->competitors->find($id) ?? [];
        AuditLog::record('create', 'ccrm_competitors', $id, null, $after);

        return $after;
    }

    /** @return array<string, mixed> */
    private function activeOrFail(string $id, bool $allowClosed = false): array
    {
        $run = $this->runs->find($id);
        if ($run === null || $run['archived_at'] !== null) {
            throw new NotFoundException();
        }
        if (!$allowClosed && in_array($run['status'], ['completed', 'cancelled'], true)) {
            throw new ValidationException(['status' => 'This research is closed. Reopen it first.']);
        }

        return $run;
    }

    /** @param array<string, mixed>|null $client */
    private static function clientActive(?array $client): bool
    {
        return $client !== null && $client['archived_at'] === null;
    }
}
