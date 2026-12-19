<?php

declare(strict_types=1);

namespace ChickCRM\Reports;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Clients\ClientRepository;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\Uuid;
use ChickCRM\Core\ValidationException;
use ChickCRM\Research\CompetitorRepository;
use ChickCRM\Research\FactRepository;
use ChickCRM\Research\RunRepository;
use ChickCRM\Website\AuditRepository;

/**
 * Versioned research reports. A new version is drafted from the client's verified facts, website
 * check, speed scores and confirmed competitors. Drafts can be edited and refreshed; final versions
 * never change (copy one to a new draft to keep working). A final version can be shared with a
 * private link that expires.
 */
final class ReportService
{
    public const SHARE_DAYS = 30;
    private const MAX_BODY = 20000;

    public function __construct(
        private readonly ReportRepository $reports = new ReportRepository(),
        private readonly ClientRepository $clients = new ClientRepository(),
        private readonly FactRepository $facts = new FactRepository(),
        private readonly AuditRepository $audits = new AuditRepository(),
        private readonly CompetitorRepository $competitors = new CompetitorRepository(),
        private readonly RunRepository $runs = new RunRepository()
    ) {
    }

    /**
     * Drafts a new version from the latest data.
     *
     * @param array<string, mixed> $input run_id?, language?
     * @return array<string, mixed>
     */
    public function generate(string $clientId, array $input): array
    {
        $client = $this->activeClient($clientId);
        $runId = null;
        if (isset($input['run_id']) && $input['run_id'] !== null && $input['run_id'] !== '') {
            $run = is_string($input['run_id']) ? $this->runs->find(strtolower($input['run_id'])) : null;
            if ($run === null || $run['client_id'] !== $clientId || $run['archived_at'] !== null) {
                throw new ValidationException(['run_id' => 'Research not found for this client.']);
            }
            $runId = (string) $run['id'];
        }
        if (isset($input['language']) && !in_array($input['language'], ReportText::LANGUAGES, true)) {
            throw new ValidationException(['language' => 'Choose English or French.']);
        }
        $lang = ReportText::language($input['language'] ?? null);

        $built = ReportBuilder::build($this->context($client, $runId), $lang);
        $id = Uuid::v7();
        $now = current_time('mysql', true);
        $version = $this->reports->nextVersion($clientId);
        $this->reports->insert($id, [
            'client_id' => $clientId,
            'run_id' => $runId,
            'version' => $version,
            'language' => $lang,
            'title' => mb_substr($built['title'], 0, 200),
            'status' => 'draft',
            'sections' => (string) wp_json_encode($built['sections']),
            'sources' => (string) wp_json_encode($built['sources']),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $report = $this->reports->find($id) ?? [];
        AuditLog::record('create', 'ccrm_research_reports', $id, null, self::auditView($report));
        ActivityService::system('client', $clientId, 'report_drafted', sprintf('Research report version %d drafted', $version));
        if ($runId !== null) {
            $this->runs->setStep($runId, 'report', 'done', sprintf('Report version %d drafted.', $version));
        }

        return $this->get($id);
    }

    /** @return list<array<string, mixed>> */
    public function list(string $clientId): array
    {
        $this->activeClient($clientId);

        return array_map(static fn (array $r): array => self::publicView($r), $this->reports->forClient($clientId));
    }

    /** @return array<string, mixed> */
    public function get(string $id): array
    {
        $report = $this->reports->find($id);
        if ($report === null || $report['archived_at'] !== null) {
            throw new NotFoundException();
        }
        $client = $this->clients->find((string) $report['client_id']);
        $view = self::publicView($report);
        $view['client_name'] = $client['display_name'] ?? null;
        $view['cited_sources'] = self::citedSources($report['sections'], $report['sources']);
        $view['facts_to_review'] = count($this->facts->forSubject('client', (string) $report['client_id'], ['unverified', 'needs_confirmation', 'ai_assumption']));
        $view['print_url'] = ReportPage::printUrl($id);

        return $view;
    }

    /**
     * Saves edits to a draft: title and section bodies (by key). Sections that are not sent stay
     * as they are.
     *
     * @param array<string, mixed> $input title?, sections?: list<array{key: string, body: string}>
     * @return array<string, mixed>
     */
    public function update(string $id, array $input): array
    {
        $report = $this->draft($id);
        $errors = [];
        $changes = [];
        if (array_key_exists('title', $input)) {
            $title = is_string($input['title']) ? trim(sanitize_text_field($input['title'])) : '';
            if ($title === '' || mb_strlen($title) > 200) {
                $errors['title'] = 'Give the report a title (200 characters at most).';
            } else {
                $changes['title'] = $title;
            }
        }
        if (array_key_exists('sections', $input)) {
            if (!is_array($input['sections'])) {
                $errors['sections'] = 'Sections must be a list.';
            } else {
                $sections = $report['sections'];
                $byKey = array_flip(array_map(static fn (array $s): string => (string) $s['key'], $sections));
                foreach ($input['sections'] as $edit) {
                    $key = is_array($edit) && is_string($edit['key'] ?? null) ? $edit['key'] : '';
                    if (!isset($byKey[$key])) {
                        $errors['sections'] = 'Unknown section.';
                        break;
                    }
                    $body = self::cleanBody($edit['body'] ?? null);
                    if ($body === null) {
                        $errors['section_' . $key] = sprintf('Text must be at most %d characters.', self::MAX_BODY);
                        continue;
                    }
                    $i = $byKey[$key];
                    if ($sections[$i]['body'] !== $body) {
                        $sections[$i]['body'] = $body;
                        $sections[$i]['edited'] = true;
                    }
                }
                $changes['sections'] = (string) wp_json_encode($sections);
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        if ($changes !== []) {
            $changes['updated_at'] = current_time('mysql', true);
            $this->reports->update($id, $changes);
            AuditLog::record('update', 'ccrm_research_reports', $id, self::auditView($report), self::auditView($this->reports->find($id) ?? []));
        }

        return $this->get($id);
    }

    /**
     * Rebuilds sections of a draft from the latest data. With keys, exactly those sections are
     * rebuilt (even if edited by hand); without, every section not edited by hand.
     *
     * @param list<mixed>|null $keys
     * @return array<string, mixed>
     */
    public function refresh(string $id, ?array $keys): array
    {
        $report = $this->draft($id);
        $sections = $report['sections'];
        if ($keys !== null) {
            $keys = array_values(array_filter($keys, static fn ($k): bool => is_string($k) && in_array($k, ReportBuilder::SECTION_KEYS, true)));
            if ($keys === []) {
                throw new ValidationException(['keys' => 'Choose which sections to rebuild.']);
            }
        } else {
            $keys = [];
            foreach ($sections as $s) {
                if (empty($s['edited']) && $s['key'] !== 'notes') {
                    $keys[] = (string) $s['key'];
                }
            }
        }
        $keys = array_values(array_diff($keys, ['notes']));
        $client = $this->activeClient((string) $report['client_id']);
        $built = ReportBuilder::build($this->context($client, $report['run_id']), (string) $report['language'], $keys, $report['sources']);
        $fresh = array_column($built['sections'], null, 'key');
        foreach ($sections as $i => $s) {
            if (isset($fresh[$s['key']])) {
                $sections[$i] = $fresh[$s['key']];
            }
        }
        $this->reports->update($id, [
            'sections' => (string) wp_json_encode($sections),
            'sources' => (string) wp_json_encode($built['sources']),
            'updated_at' => current_time('mysql', true),
        ]);
        AuditLog::record('refresh', 'ccrm_research_reports', $id, self::auditView($report), ['rebuilt' => $keys]);

        return $this->get($id);
    }

    /** @return array<string, mixed> */
    public function finalize(string $id): array
    {
        $report = $this->draft($id);
        $now = current_time('mysql', true);
        $this->reports->update($id, ['status' => 'final', 'finalized_at' => $now, 'finalized_by' => get_current_user_id() ?: null, 'updated_at' => $now]);
        AuditLog::record('finalize', 'ccrm_research_reports', $id, ['status' => 'draft'], ['status' => 'final', 'version' => $report['version']]);
        ActivityService::system('client', (string) $report['client_id'], 'report_final', sprintf('Research report version %d marked final', (int) $report['version']));

        return $this->get($id);
    }

    /**
     * New draft version holding a copy of another version's text.
     *
     * @return array<string, mixed>
     */
    public function copy(string $id): array
    {
        $source = $this->active($id);
        $clientId = (string) $source['client_id'];
        $this->activeClient($clientId);
        $newId = Uuid::v7();
        $now = current_time('mysql', true);
        $version = $this->reports->nextVersion($clientId);
        $this->reports->insert($newId, [
            'client_id' => $clientId,
            'run_id' => $source['run_id'],
            'version' => $version,
            'language' => (string) $source['language'],
            'title' => (string) $source['title'],
            'status' => 'draft',
            'sections' => (string) wp_json_encode($source['sections']),
            'sources' => (string) wp_json_encode($source['sources']),
            'created_by' => get_current_user_id() ?: null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        AuditLog::record('copy', 'ccrm_research_reports', $newId, ['from' => $id, 'version' => $source['version']], ['version' => $version]);

        return $this->get($newId);
    }

    /** Archives a draft. Final versions are kept as a record. */
    public function archive(string $id): void
    {
        $report = $this->draft($id);
        $this->reports->update($id, ['archived_at' => current_time('mysql', true)]);
        AuditLog::record('archive', 'ccrm_research_reports', $id, self::auditView($report), null);
    }

    /**
     * Creates (or replaces) the private link of a final version. The link is returned once: only
     * its hash is stored.
     *
     * @return array<string, mixed>
     */
    public function share(string $id): array
    {
        $report = $this->active($id);
        if ($report['status'] !== 'final') {
            throw new ValidationException(['status' => 'Mark the report final before sharing it.']);
        }
        $token = bin2hex(random_bytes(24));
        $expires = gmdate('Y-m-d H:i:s', time() + self::SHARE_DAYS * DAY_IN_SECONDS);
        $this->reports->update($id, ['share_hash' => hash('sha256', $token), 'share_expires_at' => $expires]);
        AuditLog::record('share', 'ccrm_research_reports', $id, null, ['expires_at' => $expires]);
        ActivityService::system('client', (string) $report['client_id'], 'report_shared', sprintf('Share link created for report version %d', (int) $report['version']));

        return $this->get($id) + ['share_url' => ReportPage::shareUrl($token)];
    }

    /** @return array<string, mixed> */
    public function unshare(string $id): array
    {
        $report = $this->active($id);
        $this->reports->update($id, ['share_hash' => null, 'share_expires_at' => null]);
        AuditLog::record('unshare', 'ccrm_research_reports', $id, ['shared' => $report['share_hash'] !== null], ['shared' => false]);

        return $this->get($id);
    }

    /** @return array<string, mixed>|null The shared report for a link, if the link is valid and not expired. */
    public function forShareToken(string $token): ?array
    {
        if (preg_match('/^[0-9a-f]{48}$/', $token) !== 1) {
            return null;
        }
        $report = $this->reports->findByShareHash(hash('sha256', $token));
        if ($report === null || $report['status'] !== 'final' || $report['share_expires_at'] === null
            || strtotime((string) $report['share_expires_at'] . ' UTC') < time()) {
            return null;
        }

        return $this->get((string) $report['id']);
    }

    /**
     * @param list<array<string, mixed>> $sections
     * @param list<array<string, mixed>> $sources
     * @return list<array<string, mixed>> Sources cited in the text, in number order.
     */
    public static function citedSources(array $sections, array $sources): array
    {
        $cited = [];
        foreach ($sections as $s) {
            if (preg_match_all('/\[(\d{1,3})\]/', (string) ($s['body'] ?? ''), $m) > 0) {
                foreach ($m[1] as $n) {
                    $cited[(int) $n] = true;
                }
            }
        }

        return array_values(array_filter($sources, static fn (array $src): bool => isset($cited[(int) ($src['n'] ?? 0)])));
    }

    /**
     * @param array<string, mixed> $client
     * @return array{client: array<string, mixed>, facts: list<array<string, mixed>>, checks: array<string, mixed>|null, speed: array{mobile: array<string, mixed>|null, desktop: array<string, mixed>|null}, competitors: list<array<string, mixed>>}
     */
    private function context(array $client, ?string $runId): array
    {
        $clientId = (string) $client['id'];
        $kinds = [];
        foreach (['checks', 'mobile', 'desktop'] as $kind) {
            $kinds[$kind] = ($runId !== null ? $this->audits->latest($runId, $kind) : null) ?? $this->audits->latestForClient($clientId, $kind);
        }

        return [
            'client' => $client,
            'facts' => $this->facts->forSubject('client', $clientId, ['verified']),
            'checks' => $kinds['checks'],
            'speed' => ['mobile' => $kinds['mobile'], 'desktop' => $kinds['desktop']],
            'competitors' => $this->competitors->forClient($clientId),
        ];
    }

    private static function cleanBody(mixed $body): ?string
    {
        if (!is_string($body)) {
            $body = '';
        }
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[^\P{C}\n\t]/u', '', $body) ?? '';
        $body = trim(wp_strip_all_tags($body, false));

        return mb_strlen($body) <= self::MAX_BODY ? $body : null;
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
        $report = $this->reports->find($id);
        if ($report === null || $report['archived_at'] !== null) {
            throw new NotFoundException();
        }

        return $report;
    }

    /** @return array<string, mixed> */
    private function draft(string $id): array
    {
        $report = $this->active($id);
        if ($report['status'] !== 'draft') {
            throw new ValidationException(['status' => 'This version is final. Copy it to a new draft to change it.']);
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function publicView(array $report): array
    {
        $shared = !empty($report['share_hash']) && !empty($report['share_expires_at'])
            && strtotime((string) $report['share_expires_at'] . ' UTC') >= time();
        unset($report['share_hash']);
        $report['shared'] = $shared;
        if (!$shared) {
            $report['share_expires_at'] = null;
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     * @return array<string, mixed>
     */
    private static function auditView(array $report): array
    {
        unset($report['share_hash']);

        return $report;
    }
}
