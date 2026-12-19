<?php

declare(strict_types=1);

namespace ChickCRM\Website;

/**
 * The CRM's own SEO and technical checks over the pages the reader fetched. Pure: it only looks at
 * what was read, so every finding can name the pages it is about.
 */
final class SiteChecks
{
    public const LEVELS = ['good', 'warning', 'problem'];
    private const LOCAL_TYPES = ['LocalBusiness', 'Organization', 'Restaurant', 'Store', 'ProfessionalService', 'FoodEstablishment', 'HomeAndConstructionBusiness', 'MedicalBusiness', 'LegalService', 'AutomotiveBusiness'];

    /**
     * @param list<array<string, mixed>> $pages Page summaries: url, status, title, description, h1, viewport, lang,
     *                                          schema_types, forms, images, images_without_alt, text_length
     * @param array{https: bool, robots_found: bool, sitemap_found: bool} $site
     * @return array{findings: list<array{key: string, level: string, title: string, detail: string, pages: list<string>}>, counts: array<string, int>}
     */
    public static function run(array $pages, array $site): array
    {
        $f = [];
        $ok = array_values(array_filter($pages, static fn (array $p): bool => (int) ($p['status'] ?? 0) >= 200 && (int) ($p['status'] ?? 0) < 300));
        $broken = array_values(array_filter($pages, static fn (array $p): bool => (int) ($p['status'] ?? 0) >= 400));

        $f[] = $site['https']
            ? self::finding('https', 'good', 'The site uses HTTPS', 'Pages load over a secure connection.')
            : self::finding('https', 'problem', 'The site does not use HTTPS', 'Browsers mark the site as "Not secure" and search engines rank it lower.');
        $f[] = $site['robots_found']
            ? self::finding('robots', 'good', 'robots.txt found', 'Search engines get crawl instructions.')
            : self::finding('robots', 'warning', 'No robots.txt', 'Not required, but most well-run sites have one that points to the sitemap.');
        $f[] = $site['sitemap_found']
            ? self::finding('sitemap', 'good', 'XML sitemap found', 'Search engines can find every page.')
            : self::finding('sitemap', 'warning', 'No XML sitemap found', 'A sitemap helps search engines find and index every page.');

        if ($broken !== []) {
            $f[] = self::finding('broken_pages', 'problem', sprintf('%d linked page(s) return an error', count($broken)), 'Visitors and search engines hit dead ends.', self::urls($broken));
        }
        if ($ok === []) {
            return self::result($f);
        }

        $noTitle = array_filter($ok, static fn (array $p): bool => trim((string) ($p['title'] ?? '')) === '');
        if ($noTitle !== []) {
            $f[] = self::finding('title_missing', 'problem', sprintf('%d page(s) have no title', count($noTitle)), 'The title is what shows in search results and browser tabs.', self::urls($noTitle));
        }
        $badLength = array_filter($ok, static function (array $p): bool {
            $len = mb_strlen(trim((string) ($p['title'] ?? '')));
            return $len > 0 && ($len < 15 || $len > 65);
        });
        if ($badLength !== []) {
            $f[] = self::finding('title_length', 'warning', sprintf('%d title(s) are too short or too long', count($badLength)), 'Aim for 15 to 65 characters so the title shows in full in search results.', self::urls($badLength));
        }
        $dupTitles = self::duplicates($ok, 'title');
        if ($dupTitles !== []) {
            $f[] = self::finding('title_duplicate', 'warning', 'Several pages share the same title', 'Each page should have its own title so search engines can tell them apart.', $dupTitles);
        }
        if ($noTitle === [] && $badLength === [] && $dupTitles === []) {
            $f[] = self::finding('titles', 'good', 'Page titles look right', 'Every page read has its own title of a good length.');
        }

        $noDesc = array_filter($ok, static fn (array $p): bool => trim((string) ($p['description'] ?? '')) === '');
        if ($noDesc !== []) {
            $f[] = self::finding('description_missing', 'warning', sprintf('%d page(s) have no meta description', count($noDesc)), 'Search engines then pick a random snippet of text for the result.', self::urls($noDesc));
        }
        $dupDesc = self::duplicates($ok, 'description');
        if ($dupDesc !== []) {
            $f[] = self::finding('description_duplicate', 'warning', 'Several pages share the same meta description', 'Each page should describe itself.', $dupDesc);
        }
        if ($noDesc === [] && $dupDesc === []) {
            $f[] = self::finding('descriptions', 'good', 'Meta descriptions are in place', 'Every page read has its own description.');
        }

        $noH1 = array_filter($ok, static fn (array $p): bool => ($p['h1'] ?? []) === []);
        $manyH1 = array_filter($ok, static fn (array $p): bool => count($p['h1'] ?? []) > 1);
        if ($noH1 !== []) {
            $f[] = self::finding('h1_missing', 'warning', sprintf('%d page(s) have no main heading (H1)', count($noH1)), 'The main heading tells visitors and search engines what the page is about.', self::urls($noH1));
        }
        if ($manyH1 !== []) {
            $f[] = self::finding('h1_multiple', 'warning', sprintf('%d page(s) have more than one H1', count($manyH1)), 'One main heading per page is clearer.', self::urls($manyH1));
        }

        $noViewport = array_filter($ok, static fn (array $p): bool => empty($p['viewport']));
        $f[] = $noViewport !== []
            ? self::finding('viewport', 'problem', sprintf('%d page(s) are not set up for phones', count($noViewport)), 'Without a viewport tag, phones show the desktop page zoomed out.', self::urls($noViewport))
            : self::finding('viewport', 'good', 'Pages are set up for phones', 'Every page read has a mobile viewport.');

        $noLang = array_filter($ok, static fn (array $p): bool => trim((string) ($p['lang'] ?? '')) === '');
        if ($noLang !== []) {
            $f[] = self::finding('lang', 'warning', sprintf('%d page(s) do not declare their language', count($noLang)), 'Screen readers and search engines use it, which matters for a French and English audience.', self::urls($noLang));
        }

        $types = [];
        foreach ($ok as $p) {
            foreach ((array) ($p['schema_types'] ?? []) as $t) {
                $types[(string) $t] = true;
            }
        }
        $local = array_intersect(array_keys($types), self::LOCAL_TYPES);
        if ($types === []) {
            $f[] = self::finding('schema', 'warning', 'No structured data', 'Business details marked up with schema.org help Google show hours, address and reviews.');
        } elseif ($local === []) {
            $f[] = self::finding('schema', 'warning', 'Structured data has no business details', sprintf('Found: %s. A LocalBusiness or Organization block is missing.', implode(', ', array_slice(array_keys($types), 0, 8))));
        } else {
            $f[] = self::finding('schema', 'good', 'Business structured data found', 'Found: ' . implode(', ', array_slice(array_keys($types), 0, 8)) . '.');
        }

        $images = array_sum(array_map(static fn (array $p): int => (int) ($p['images'] ?? 0), $ok));
        $noAlt = array_sum(array_map(static fn (array $p): int => (int) ($p['images_without_alt'] ?? 0), $ok));
        if ($noAlt > 0) {
            $pagesNoAlt = array_filter($ok, static fn (array $p): bool => (int) ($p['images_without_alt'] ?? 0) > 0);
            $f[] = self::finding('alt_text', 'warning', sprintf('%d of %d images have no alt text', $noAlt, $images), 'Alt text describes images to blind visitors and to search engines.', self::urls($pagesNoAlt));
        } elseif ($images > 0) {
            $f[] = self::finding('alt_text', 'good', 'Images have alt text', sprintf('All %d images read have a description.', $images));
        }

        $thin = array_filter($ok, static fn (array $p): bool => (int) ($p['text_length'] ?? 0) < 300);
        if ($thin !== []) {
            $f[] = self::finding('thin_content', 'warning', sprintf('%d page(s) have very little text', count($thin)), 'Pages with under about 50 words give search engines little to rank.', self::urls($thin));
        }

        $forms = array_filter($ok, static fn (array $p): bool => (int) ($p['forms'] ?? 0) > 0);
        $f[] = $forms !== []
            ? self::finding('contact_form', 'good', 'A form was found', 'Visitors can get in touch from the site.', self::urls($forms))
            : self::finding('contact_form', 'warning', 'No form found on the pages read', 'A contact or quote form turns visitors into leads.');

        return self::result($f);
    }

    /**
     * @param list<array{key: string, level: string, title: string, detail: string, pages: list<string>}> $findings
     * @return array{findings: list<array{key: string, level: string, title: string, detail: string, pages: list<string>}>, counts: array<string, int>}
     */
    private static function result(array $findings): array
    {
        $order = ['problem' => 0, 'warning' => 1, 'good' => 2];
        usort($findings, static fn (array $a, array $b): int => $order[$a['level']] <=> $order[$b['level']]);
        $counts = ['good' => 0, 'warning' => 0, 'problem' => 0];
        foreach ($findings as $item) {
            $counts[$item['level']]++;
        }

        return ['findings' => $findings, 'counts' => $counts];
    }

    /**
     * @param list<string> $pages
     * @return array{key: string, level: string, title: string, detail: string, pages: list<string>}
     */
    private static function finding(string $key, string $level, string $title, string $detail, array $pages = []): array
    {
        return ['key' => $key, 'level' => $level, 'title' => $title, 'detail' => $detail, 'pages' => array_slice($pages, 0, 10)];
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     * @return list<string>
     */
    private static function urls(array $pages): array
    {
        return array_values(array_map(static fn (array $p): string => (string) $p['url'], $pages));
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @return list<string> URLs of pages whose field value is shared with another page.
     */
    private static function duplicates(array $pages, string $field): array
    {
        $by = [];
        foreach ($pages as $p) {
            $value = mb_strtolower(trim((string) ($p[$field] ?? '')));
            if ($value !== '') {
                $by[$value][] = (string) $p['url'];
            }
        }
        $out = [];
        foreach ($by as $urls) {
            if (count($urls) > 1) {
                array_push($out, ...$urls);
            }
        }

        return $out;
    }
}
