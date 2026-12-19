<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\NotFoundException;
use ChickCRM\Core\ValidationException;
use ChickCRM\Research\RunRepository;

/**
 * The website part of a research run: start reading the site and measuring its speed, and show
 * what came back (checks, scores, pages read).
 */
final class WebsiteService
{
    public function __construct(
        private readonly RunRepository $runs = new RunRepository(),
        private readonly AuditRepository $audits = new AuditRepository(),
        private readonly SourceRepository $sources = new SourceRepository(),
        private readonly Crawler $crawler = new Crawler(),
        private readonly PageSpeed $pageSpeed = new PageSpeed()
    ) {
    }

    /** Called when a run learns the business's website: read it and measure it straight away. */
    public function autoStart(string $runId, string $url): void
    {
        if (!(bool) apply_filters('ccrm_auto_read_website', true, $runId)) {
            return;
        }
        $this->crawler->queue($runId, $url);
        $this->pageSpeed->queue($runId, $url);
    }

    /** @return array<string, mixed> */
    public function overview(string $runId): array
    {
        $run = $this->runs->find($runId);
        if ($run === null || $run['archived_at'] !== null) {
            throw new NotFoundException();
        }
        $steps = array_column($this->runs->steps($runId), null, 'step_key');
        $speed = [];
        foreach (['mobile', 'desktop'] as $kind) {
            $speed[$kind] = $this->audits->latest($runId, $kind);
        }

        return [
            'run_id' => $runId,
            'website_url' => $run['website_url'],
            'crawl' => ['step' => $steps['crawl'], 'progress' => Crawler::progress($runId)],
            'checks' => $this->audits->latest($runId, 'checks'),
            'speed_step' => $steps['audit'],
            'speed' => $speed,
            'speed_running' => PageSpeed::running($runId),
            'pagespeed_configured' => PageSpeed::keySource() !== null,
            'pages' => $this->sources->forRun($runId),
        ];
    }

    /** @return array<string, mixed> */
    public function read(string $runId): array
    {
        $run = $this->openRun($runId);
        if (Crawler::progress($runId) !== null) {
            throw new ValidationException(['website' => 'The website is already being read.']);
        }
        $this->sources->deleteForRun($runId);
        $this->crawler->queue($runId, (string) $run['website_url']);
        AuditLog::record('website_read_start', 'ccrm_research_runs', $runId, null, ['url' => $run['website_url']]);

        return $this->overview($runId);
    }

    /** @return array<string, mixed> */
    public function measure(string $runId): array
    {
        $run = $this->openRun($runId);
        if (PageSpeed::keySource() === null) {
            throw new ValidationException(['pagespeed' => 'Add a free Google PageSpeed key in Settings & security first.']);
        }
        if (PageSpeed::running($runId)) {
            throw new ValidationException(['pagespeed' => 'Speed is already being measured.']);
        }
        $this->pageSpeed->queue($runId, (string) $run['website_url']);
        AuditLog::record('website_speed_start', 'ccrm_research_runs', $runId, null, ['url' => $run['website_url']]);

        return $this->overview($runId);
    }

    /** @return array<string, mixed> */
    private function openRun(string $runId): array
    {
        $run = $this->runs->find($runId);
        if ($run === null || $run['archived_at'] !== null) {
            throw new NotFoundException();
        }
        if (in_array($run['status'], ['completed', 'cancelled'], true)) {
            throw new ValidationException(['status' => 'This research is closed. Reopen it first.']);
        }
        if (empty($run['website_url'])) {
            throw new ValidationException(['website' => 'The business\'s website is not known yet.']);
        }

        return $run;
    }
}
