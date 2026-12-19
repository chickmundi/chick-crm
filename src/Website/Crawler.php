<?php

declare(strict_types=1);

namespace ChickCRM\Website;

use ChickCRM\Activities\ActivityService;
use ChickCRM\Audit\AuditLog;
use ChickCRM\Core\Uuid;
use ChickCRM\Research\FactFields;
use ChickCRM\Research\FactService;
use ChickCRM\Research\Provenance;
use ChickCRM\Research\RunRepository;

/**
 * Reads a business's own website in short WP-Cron steps (shared hosting has no long-running
 * workers): up to 25 pages on the same site, robots.txt respected, 2 MB and 10 s per page.
 * Page content is untrusted data: it is parsed, stored as a source and turned into facts for
 * review. Nothing in it is ever followed as an instruction.
 */
final class Crawler
{
    public const HOOK = 'ccrm_research_crawl';
    public const MAX_PAGES = 25;
    private const PER_TICK = 5;
    private const TICK_SECONDS = 20;
    private const MAX_TICKS = 30;
    private const MAX_BYTES = 2 * 1024 * 1024;
    private const MAX_QUEUE = 200;
    private const STATE = 'ccrm_crawl_';
    private const AGENT_TOKEN = 'ChickCRM';
    private const SKIP_EXT = '/\.(pdf|jpe?g|png|gif|webp|svg|ico|zip|rar|7z|mp3|mp4|mov|avi|webm|docx?|xlsx?|pptx?|css|js|json|xml|txt|woff2?|ttf|eot)$/i';
    private const SKIP_PATHS = ['/wp-admin', '/wp-login', '/wp-json', '/cart', '/panier', '/checkout', '/commande', '/my-account', '/mon-compte',
        '/feed', '/tag/', '/author/', '/xmlrpc', '/cdn-cgi/', '/login', '/signin', '/account'];
    private const PRIORITY_WORDS = ['contact' => 9, 'nous-joindre' => 9, 'joindre' => 8, 'about' => 8, 'a-propos' => 8, 'apropos' => 8, 'qui-sommes' => 8,
        'service' => 7, 'menu' => 7, 'produit' => 6, 'product' => 6, 'boutique' => 6, 'shop' => 6, 'tarif' => 6, 'pricing' => 6, 'prix' => 5,
        'equipe' => 5, 'team' => 5, 'horaire' => 5, 'hours' => 5, 'avis' => 4, 'review' => 4, 'temoignage' => 4, 'testimonial' => 4,
        'faq' => 4, 'galerie' => 3, 'gallery' => 3, 'portfolio' => 3, 'realisation' => 3, 'blog' => 1];

    public function __construct(
        private readonly RunRepository $runs = new RunRepository(),
        private readonly SourceRepository $sources = new SourceRepository(),
        private readonly AuditRepository $audits = new AuditRepository(),
        private readonly FactService $facts = new FactService()
    ) {
    }

    public function register(): void
    {
        add_action(self::HOOK, [$this, 'tick'], 10, 1);
    }

    public static function userAgent(): string
    {
        return self::AGENT_TOKEN . '/1.0 (+' . home_url('/') . '; website review for a quote)';
    }

    /** Starts (or restarts) reading the site. The pages of an earlier read for this run are replaced. */
    public function queue(string $runId, string $url): void
    {
        $start = FactFields::normalizeUrl($url);
        if ($start === null) {
            return;
        }
        if (parse_url($start, PHP_URL_PATH) === null) {
            $start .= '/';
        }
        update_option(self::STATE . $runId, [
            'start' => $start,
            'site' => Provenance::registrable((string) parse_url($start, PHP_URL_HOST)),
            'queue' => [$start => 100],
            'seen' => [$start => true],
            'pages' => [],
            'robots' => null,
            'robots_found' => false,
            'sitemap_found' => false,
            'https' => str_starts_with($start, 'https://'),
            'ticks' => 0,
        ], false);
        $this->runs->setStep($runId, 'crawl', 'running', 'Reading ' . $start);
        $this->schedule($runId, 0);
    }

    /** @return array<string, mixed>|null Progress of a read in progress. */
    public static function progress(string $runId): ?array
    {
        $state = get_option(self::STATE . $runId);
        if (!is_array($state)) {
            return null;
        }

        return ['pages_read' => count($state['pages']), 'max_pages' => self::MAX_PAGES, 'queued' => count($state['queue'])];
    }

    public function tick(string $runId): void
    {
        if (!Uuid::isValid($runId)) {
            return;
        }
        $state = get_option(self::STATE . $runId);
        if (!is_array($state)) {
            return;
        }
        $lock = 'ccrm_crawl_lock_' . $runId;
        if (get_transient($lock) !== false) {
            return;
        }
        set_transient($lock, 1, 90);
        $deadline = microtime(true) + self::TICK_SECONDS;
        $state['ticks']++;

        if ($state['robots'] === null) {
            $this->readRobotsAndSitemap($state);
        }
        $robots = is_string($state['robots']) ? RobotsRules::parse($state['robots'], self::AGENT_TOKEN) : RobotsRules::allowAll();

        $done = 0;
        while ($state['queue'] !== [] && count($state['pages']) < self::MAX_PAGES && $done < self::PER_TICK && microtime(true) < $deadline) {
            arsort($state['queue']);
            $url = (string) array_key_first($state['queue']);
            unset($state['queue'][$url]);
            $path = (string) (parse_url($url, PHP_URL_PATH) ?? '/');
            $query = parse_url($url, PHP_URL_QUERY);
            if (!$robots->allows($path . (is_string($query) ? '?' . $query : ''))) {
                continue;
            }
            $done++;
            $this->readPage($runId, $url, $state);
        }

        $finished = $state['queue'] === [] || count($state['pages']) >= self::MAX_PAGES || $state['ticks'] >= self::MAX_TICKS;
        if ($finished) {
            delete_option(self::STATE . $runId);
            delete_transient($lock);
            $this->finish($runId, $state);
            return;
        }
        update_option(self::STATE . $runId, $state, false);
        delete_transient($lock);
        $this->schedule($runId, 1);
    }

    /** Whether a link is worth reading: same site, a web page, not an admin, cart or file link. */
    public static function wanted(string $url, string $site): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if ($site === '' || Provenance::registrable($host) !== $site) {
            return false;
        }
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? '/'));
        if (preg_match(self::SKIP_EXT, $path) === 1 || preg_match('#/page/\d+#', $path) === 1) {
            return false;
        }
        foreach (self::SKIP_PATHS as $skip) {
            if (str_starts_with($path, $skip) || str_contains($path, $skip . '/')) {
                return false;
            }
        }
        $query = strtolower((string) parse_url($url, PHP_URL_QUERY));

        return !str_contains($query, 'add-to-cart') && !str_contains($query, 'replytocom') && !str_contains($query, 's=') && strlen($url) <= 500;
    }

    /** Higher first: contact, about and service pages before blog posts; shallow before deep. */
    public static function priority(string $url): int
    {
        $path = strtolower(rawurldecode((string) (parse_url($url, PHP_URL_PATH) ?? '/')));
        $score = 0;
        foreach (self::PRIORITY_WORDS as $word => $points) {
            if (str_contains($path, $word)) {
                $score = max($score, $points * 5);
            }
        }
        $depth = count(array_filter(explode('/', $path), static fn (string $s): bool => $s !== ''));

        return $score + max(0, 20 - $depth * 5) - (parse_url($url, PHP_URL_QUERY) !== null ? 10 : 0);
    }

    private function schedule(string $runId, int $delay): void
    {
        if (!wp_next_scheduled(self::HOOK, [$runId])) {
            wp_schedule_single_event(time() + $delay, self::HOOK, [$runId]);
        }
    }

    /** @param array<string, mixed> $state */
    private function readRobotsAndSitemap(array &$state): void
    {
        $parts = parse_url((string) $state['start']);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
        $state['robots'] = false;
        $res = $this->get($origin . '/robots.txt', 512 * 1024);
        if ($res !== null && $res['status'] === 200 && !str_contains(strtolower($res['type']), 'html')) {
            $state['robots'] = $res['body'];
            $state['robots_found'] = true;
        }
        $rules = is_string($state['robots']) ? RobotsRules::parse($state['robots'], self::AGENT_TOKEN) : RobotsRules::allowAll();
        $candidates = $rules->sitemaps !== [] ? $rules->sitemaps : [$origin . '/sitemap.xml', $origin . '/sitemap_index.xml', $origin . '/wp-sitemap.xml'];
        foreach (array_slice($candidates, 0, 3) as $sitemapUrl) {
            $res = $this->get($sitemapUrl, self::MAX_BYTES);
            if ($res === null || $res['status'] !== 200 || preg_match('/<(urlset|sitemapindex)\b/i', $res['body']) !== 1) {
                continue;
            }
            $state['sitemap_found'] = true;
            // Page addresses from a page sitemap go into the queue; a sitemap index is not followed further.
            if (preg_match('/<urlset\b/i', $res['body']) === 1 && preg_match_all('#<loc>\s*([^<\s]+)\s*</loc>#i', $res['body'], $m) > 0) {
                foreach (array_slice($m[1], 0, 100) as $loc) {
                    $this->enqueue(html_entity_decode($loc, ENT_QUOTES | ENT_XML1), $state, -5);
                }
            }
            break;
        }
    }

    /** @param array<string, mixed> $state */
    private function enqueue(string $url, array &$state, int $bonus = 0): void
    {
        $url = PageParser::absolute($url, (string) $state['start']);
        if ($url === null || isset($state['seen'][$url]) || count($state['queue']) >= self::MAX_QUEUE || !self::wanted($url, (string) $state['site'])) {
            return;
        }
        $state['seen'][$url] = true;
        $state['queue'][$url] = self::priority($url) + $bonus;
    }

    /** @param array<string, mixed> $state */
    private function readPage(string $runId, string $url, array &$state): void
    {
        $now = current_time('mysql', true);
        $res = $this->get($url, self::MAX_BYTES, 'text/html,application/xhtml+xml');
        if ($res === null) {
            $state['pages'][] = ['url' => $url, 'status' => 0, 'error' => 'Could not connect'];
            return;
        }
        $finalUrl = $res['url'];
        if ($url === $state['start']) {
            $state['https'] = str_starts_with($finalUrl, 'https://');
        }
        if ($finalUrl !== $url) {
            if (!self::wanted($finalUrl, (string) $state['site']) || isset($state['seen'][$finalUrl])) {
                return; // Redirects off the site or to a page already read.
            }
            $state['seen'][$finalUrl] = true;
        }
        if ($res['status'] >= 400 || !str_contains(strtolower($res['type']), 'html')) {
            if ($res['status'] >= 400) {
                $state['pages'][] = ['url' => $finalUrl, 'status' => $res['status']];
            }
            return;
        }
        $page = PageParser::parse($res['body'], $finalUrl);
        $this->sources->insert(Uuid::v7(), [
            'run_id' => $runId,
            'kind' => 'web_page',
            'url' => mb_substr($finalUrl, 0, 1000),
            'title' => $page['title'] !== null ? mb_substr($page['title'], 0, 300) : null,
            'http_status' => $res['status'],
            'content_hash' => hash('sha256', $page['text']),
            'content_text' => $page['text'],
            'fetched_at' => $now,
            'created_at' => $now,
        ]);
        $summary = $page;
        unset($summary['text'], $summary['links']);
        $summary['url'] = $finalUrl;
        $summary['status'] = $res['status'];
        $summary['text_length'] = mb_strlen($page['text']);
        $state['pages'][] = $summary;
        foreach ($page['links'] as $link) {
            $this->enqueue($link, $state);
        }
    }

    /**
     * @return array{status: int, type: string, body: string, url: string}|null
     */
    private function get(string $url, int $maxBytes, string $accept = '*/*'): ?array
    {
        $response = wp_safe_remote_get($url, [
            'timeout' => 10,
            'redirection' => 3,
            'limit_response_size' => $maxBytes,
            'user-agent' => self::userAgent(),
            'headers' => ['Accept' => $accept, 'Accept-Language' => 'fr-CA,fr;q=0.9,en;q=0.8'],
        ]);
        if (is_wp_error($response)) {
            return null;
        }
        $final = $url;
        $raw = $response['http_response'];
        if ($raw instanceof \WP_HTTP_Requests_Response) {
            $final = PageParser::absolute($raw->get_response_object()->url, $url) ?? $url;
        }
        $type = wp_remote_retrieve_header($response, 'content-type');

        return [
            'status' => (int) wp_remote_retrieve_response_code($response),
            'type' => is_array($type) ? (string) reset($type) : (string) $type,
            'body' => (string) wp_remote_retrieve_body($response),
            'url' => $final,
        ];
    }

    /** @param array<string, mixed> $state */
    private function finish(string $runId, array $state): void
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            return;
        }
        $clientId = (string) $run['client_id'];
        $pages = $state['pages'];
        $read = array_values(array_filter($pages, static fn (array $p): bool => isset($p['title']) || array_key_exists('h1', $p)));
        $now = current_time('mysql', true);
        if ($read === []) {
            $first = $pages[0] ?? null;
            $why = $first === null ? 'robots.txt does not allow reading it, or it is not a web page'
                : (($first['status'] ?? 0) === 0 ? 'the site did not answer' : 'it answered with error ' . $first['status']);
            $this->runs->setStep($runId, 'crawl', 'failed', 'Could not read the website: ' . $why . '.');
            AuditLog::record('website_read', 'ccrm_research_runs', $runId, null, ['pages' => 0, 'error' => $why]);
            return;
        }

        $checks = SiteChecks::run($pages, ['https' => (bool) $state['https'], 'robots_found' => (bool) $state['robots_found'], 'sitemap_found' => (bool) $state['sitemap_found']]);
        $platforms = [];
        $generator = null;
        foreach ($read as $p) {
            foreach ((array) ($p['platform_hints'] ?? []) as $hint) {
                $platforms[(string) $hint] = true;
            }
            $generator ??= $p['generator'] ?? null;
        }
        $this->audits->insert(Uuid::v7(), [
            'run_id' => $runId,
            'client_id' => $clientId,
            'url' => mb_substr((string) $state['start'], 0, 1000),
            'kind' => 'checks',
            'metrics' => (string) wp_json_encode($checks['counts'] + ['pages_read' => count($read)]),
            'findings' => (string) wp_json_encode([
                'findings' => $checks['findings'],
                'pages' => array_map(static fn (array $p): array => ['url' => $p['url'], 'status' => $p['status'] ?? 0, 'title' => $p['title'] ?? null], $pages),
                'platforms' => array_keys($platforms),
                'generator' => $generator,
            ]),
            'created_at' => $now,
        ]);

        $added = $this->recordFacts($runId, $clientId, (string) ($run['website_url'] ?? $state['start']), $read, array_keys($platforms));
        $this->runs->setStep($runId, 'crawl', 'done', sprintf('%d pages read.', count($read)));
        if ($added['social'] > 0) {
            $this->runs->setStep($runId, 'social', 'done', sprintf('%d profile link(s) found on the website.', $added['social']));
        }
        if ($added['total'] > 0) {
            $this->runs->setStep($runId, 'review', 'waiting', 'Facts are waiting for review.');
            if (in_array($run['status'], ['identifying', 'researching'], true)) {
                $this->runs->update($runId, ['status' => 'review', 'updated_at' => $now]);
            }
        }
        AuditLog::record('website_read', 'ccrm_research_runs', $runId, null, ['pages' => count($read), 'facts_added' => $added['total']] + $checks['counts']);
        ActivityService::system('client', $clientId, 'website_read', sprintf(
            'The CRM read %d pages of the website: %d problem(s), %d warning(s), %d new fact(s) to review',
            count($read),
            $checks['counts']['problem'],
            $checks['counts']['warning'],
            $added['total']
        ));
    }

    /**
     * Facts found on the business's own pages, each pointing to the page it came from.
     *
     * @param list<array<string, mixed>> $pages
     * @param list<string> $platforms
     * @return array{total: int, social: int}
     */
    private function recordFacts(string $runId, string $clientId, string $official, array $pages, array $platforms): array
    {
        $total = 0;
        $social = 0;
        $seen = [];
        $add = function (string $field, string $value, string $source, string $evidence) use ($runId, $clientId, $official, &$total, &$seen): bool {
            [$normalized] = FactFields::normalize($field, $value);
            if ($normalized === null || isset($seen[$field . '|' . $normalized])) {
                return false;
            }
            $seen[$field . '|' . $normalized] = true;
            $ok = $this->facts->record('client', $clientId, [
                'field_key' => $field, 'value' => $normalized, 'source_url' => $source, 'evidence_quote' => $evidence, 'inferred' => false,
            ], $runId, $official) !== null;
            if ($ok) {
                $total++;
            }
            return $ok;
        };
        $emails = 0;
        $phones = 0;
        foreach ($pages as $p) {
            $url = (string) $p['url'];
            foreach ((array) ($p['social'] ?? []) as $field => $link) {
                if ($add((string) $field, (string) $link, $url, 'Link on the page: ' . $link)) {
                    $social++;
                }
            }
            foreach ((array) ($p['emails'] ?? []) as $email) {
                if ($emails < 3 && $add('contact.email', (string) $email, $url, 'Email link on the page: ' . $email)) {
                    $emails++;
                }
            }
            foreach ((array) ($p['phones'] ?? []) as $phone) {
                if ($phones < 3 && $add('contact.phone', (string) $phone, $url, 'Phone link on the page: ' . $phone)) {
                    $phones++;
                }
            }
        }
        $cms = array_values(array_diff($platforms, ['Elementor', 'WooCommerce']));
        if ($cms !== []) {
            $extras = array_values(array_intersect($platforms, ['Elementor', 'WooCommerce']));
            $value = $cms[0] . ($extras !== [] ? ' (with ' . implode(' and ', $extras) . ')' : '');
            $add('website.platform', $value, (string) ($pages[0]['url'] ?? $official), 'Detected from the page code: ' . implode(', ', $platforms));
        }

        return ['total' => $total, 'social' => $social];
    }
}
