<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\Uuid;
use ChickCRM\Research\RunRepository;
use ChickCRM\Security\SecretBox;

/**
 * Google PageSpeed Insights scores (free with a Google API key), one device per WP-Cron step.
 * The key comes from the CCRM_PAGESPEED_API_KEY constant in wp-config.php, or from Settings where it
 * is stored encrypted. It is only ever sent from the server to Google, never to the browser.
 */
final class PageSpeed
{
    public const HOOK = 'ccrm_research_audit';
    public const OPTION_KEY = 'ccrm_pagespeed_key';
    private const STATE = 'ccrm_psi_';
    private const ENDPOINT = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
    private const METRICS = ['first-contentful-paint', 'largest-contentful-paint', 'total-blocking-time', 'cumulative-layout-shift', 'speed-index'];
    private const MAX_SCREENSHOT = 300000;

    public function __construct(
        private readonly RunRepository $runs = new RunRepository(),
        private readonly AuditRepository $audits = new AuditRepository()
    ) {
    }

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'tick'], 10, 1);
    }

    /** Where the key comes from: "constant", "settings" or null when there is none. */
    public static function keySource(): ?string
    {
        if (defined('CCRM_PAGESPEED_API_KEY') && is_string(constant('CCRM_PAGESPEED_API_KEY')) && constant('CCRM_PAGESPEED_API_KEY') !== '') {
            return 'constant';
        }

        return is_string(get_option(self::OPTION_KEY)) && get_option(self::OPTION_KEY) !== '' ? 'settings' : null;
    }

    public static function validKey(string $key): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{30,60}$/', $key) === 1;
    }

    /** Saves (or with an empty string, removes) the key kept in Settings. */
    public static function saveKey(string $key): void
    {
        if ($key === '') {
            delete_option(self::OPTION_KEY);
            return;
        }
        update_option(self::OPTION_KEY, SecretBox::fromSalts('pagespeed')->seal($key), false);
    }

    private static function key(): ?string
    {
        if (self::keySource() === 'constant') {
            return (string) constant('CCRM_PAGESPEED_API_KEY');
        }
        $sealed = get_option(self::OPTION_KEY);

        return is_string($sealed) && $sealed !== '' ? SecretBox::fromSalts('pagespeed')->open($sealed) : null;
    }

    /** @return bool false when no key is set up */
    public function queue(string $runId, string $url): bool
    {
        if (self::keySource() === null) {
            $this->runs->setStep($runId, 'audit', 'skipped', 'Speed scores need a free Google PageSpeed key: add it in Settings & security.');
            return false;
        }
        update_option(self::STATE . $runId, ['url' => $url, 'todo' => ['mobile', 'desktop'], 'errors' => []], false);
        $this->runs->setStep($runId, 'audit', 'running', 'Measuring speed on phone and computer.');
        if (!wp_next_scheduled(self::HOOK, [$runId])) {
            wp_schedule_single_event(time(), self::HOOK, [$runId]);
        }

        return true;
    }

    public static function running(string $runId): bool
    {
        return is_array(get_option(self::STATE . $runId));
    }

    public function tick(string $runId): void
    {
        if (!Uuid::isValid($runId)) {
            return;
        }
        $state = get_option(self::STATE . $runId);
        $lock = 'ccrm_psi_lock_' . $runId;
        if (!is_array($state) || get_transient($lock) !== false) {
            return;
        }
        set_transient($lock, 1, 120);
        $strategy = array_shift($state['todo']);
        $run = $this->runs->find($runId);
        if ($run !== null && is_string($strategy)) {
            $result = $this->measure((string) $state['url'], $strategy);
            if (is_string($result)) {
                $state['errors'][] = ucfirst($strategy) . ': ' . $result;
            } else {
                $this->audits->insert(Uuid::v7(), [
                    'run_id' => $runId,
                    'client_id' => (string) $run['client_id'],
                    'url' => mb_substr((string) $state['url'], 0, 1000),
                    'kind' => $strategy,
                    'performance' => $result['scores']['performance'],
                    'accessibility' => $result['scores']['accessibility'],
                    'seo' => $result['scores']['seo'],
                    'best_practices' => $result['scores']['best_practices'],
                    'metrics' => (string) wp_json_encode($result['metrics']),
                    'findings' => (string) wp_json_encode($result['opportunities']),
                    'screenshot' => $result['screenshot'],
                    'created_at' => current_time('mysql', true),
                ]);
            }
        }
        if ($state['todo'] !== [] && $run !== null) {
            update_option(self::STATE . $runId, $state, false);
            delete_transient($lock);
            wp_schedule_single_event(time() + 1, self::HOOK, [$runId]);
            return;
        }
        delete_option(self::STATE . $runId);
        delete_transient($lock);
        if ($run === null) {
            return;
        }
        $failed = count($state['errors']);
        $this->runs->setStep(
            $runId,
            'audit',
            $failed >= 2 ? 'failed' : 'done',
            $failed === 0 ? 'Phone and computer speed measured.' : implode(' ', $state['errors'])
        );
        AuditLog::record('website_speed', 'ccrm_research_runs', $runId, null, ['errors' => $failed]);
    }

    /**
     * @return string|array{scores: array<string, ?int>, metrics: array<string, mixed>, opportunities: list<array<string, mixed>>, screenshot: ?string}
     */
    private function measure(string $url, string $strategy): string|array
    {
        $key = self::key();
        if ($key === null) {
            return 'The saved key could not be read. Save it again in Settings.';
        }
        $query = http_build_query(['url' => $url, 'strategy' => $strategy, 'key' => $key]);
        foreach (['PERFORMANCE', 'ACCESSIBILITY', 'SEO', 'BEST_PRACTICES'] as $category) {
            $query .= '&category=' . $category;
        }
        $response = wp_remote_get(self::ENDPOINT . '?' . $query, ['timeout' => 90, 'user-agent' => Crawler::userAgent()]);
        if (is_wp_error($response)) {
            return 'Google did not answer in time.';
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $json = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($status !== 200 || !is_array($json)) {
            $message = is_array($json) && is_string($json['error']['message'] ?? null) ? $json['error']['message'] : 'HTTP ' . $status;
            // Never echo anything that could contain the key.
            return 'Google refused the check (' . mb_substr(str_replace($key, '…', $message), 0, 160) . ').';
        }

        return self::parse($json);
    }

    /**
     * Turns a PageSpeed Insights answer into scores (0–100), lab metrics, the main failing audits
     * and the final screenshot (only a data:image JPEG/PNG/WebP is kept).
     *
     * @param array<string, mixed> $json
     * @return array{scores: array<string, ?int>, metrics: array<string, mixed>, opportunities: list<array<string, mixed>>, screenshot: ?string}
     */
    public static function parse(array $json): array
    {
        $lh = is_array($json['lighthouseResult'] ?? null) ? $json['lighthouseResult'] : [];
        $categories = is_array($lh['categories'] ?? null) ? $lh['categories'] : [];
        $audits = is_array($lh['audits'] ?? null) ? $lh['audits'] : [];
        $score = static function (string $key) use ($categories): ?int {
            $value = $categories[$key]['score'] ?? null;
            return is_numeric($value) ? (int) round((float) $value * 100) : null;
        };
        $metrics = [];
        foreach (self::METRICS as $key) {
            $audit = $audits[$key] ?? null;
            if (is_array($audit)) {
                $metrics[$key] = [
                    'title' => is_string($audit['title'] ?? null) ? mb_substr($audit['title'], 0, 100) : $key,
                    'display' => is_string($audit['displayValue'] ?? null) ? mb_substr($audit['displayValue'], 0, 40) : null,
                    'score' => is_numeric($audit['score'] ?? null) ? (int) round((float) $audit['score'] * 100) : null,
                ];
            }
        }
        $field = $json['loadingExperience']['overall_category'] ?? null;
        if (is_string($field) && preg_match('/^[A-Z_]{2,30}$/', $field) === 1) {
            $metrics['field_overall'] = $field;
        }

        $opportunities = [];
        foreach ($audits as $id => $audit) {
            if (!is_array($audit) || in_array($id, self::METRICS, true) || !in_array($audit['scoreDisplayMode'] ?? '', ['numeric', 'binary', 'metricSavings'], true)) {
                continue;
            }
            $value = $audit['score'] ?? null;
            if (!is_numeric($value) || (float) $value >= 0.9) {
                continue;
            }
            $opportunities[] = [
                'id' => mb_substr((string) $id, 0, 80),
                'title' => is_string($audit['title'] ?? null) ? mb_substr(strip_tags($audit['title']), 0, 200) : (string) $id,
                'display' => is_string($audit['displayValue'] ?? null) ? mb_substr($audit['displayValue'], 0, 80) : null,
                'score' => (int) round((float) $value * 100),
            ];
        }
        usort($opportunities, static fn (array $a, array $b): int => $a['score'] <=> $b['score']);

        $shot = $audits['final-screenshot']['details']['data'] ?? null;
        $screenshot = is_string($shot) && strlen($shot) <= self::MAX_SCREENSHOT
            && preg_match('#^data:image/(jpeg|png|webp);base64,[A-Za-z0-9+/=]+$#', $shot) === 1 ? $shot : null;

        return [
            'scores' => [
                'performance' => $score('performance'),
                'accessibility' => $score('accessibility'),
                'seo' => $score('seo'),
                'best_practices' => $score('best-practices'),
            ],
            'metrics' => $metrics,
            'opportunities' => array_slice($opportunities, 0, 15),
            'screenshot' => $screenshot,
        ];
    }
}
