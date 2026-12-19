<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

/**
 * Starting workflow templates per project type. They are configuration, editable later from
 * settings; creating a project copies the template, so editing a template never changes
 * projects that already exist.
 *
 * @phpstan-type Template array{stages: list<array{key: string, name: string}>, tasks: list<array{stage: string, title: string, offset_days: int}>}
 */
final class DefaultTemplates
{
    /** Shared workflow for website projects. */
    public const STAGES = [
        ['key' => 'discovery', 'name' => 'Discovery'],
        ['key' => 'planning', 'name' => 'Planning'],
        ['key' => 'design', 'name' => 'Design'],
        ['key' => 'content', 'name' => 'Content'],
        ['key' => 'development', 'name' => 'Development'],
        ['key' => 'review', 'name' => 'Review'],
        ['key' => 'launch', 'name' => 'Launch'],
        ['key' => 'aftercare', 'name' => 'Aftercare'],
    ];

    /** @return list<array{key: string, name: string, description: string, template: Template}> */
    public static function all(): array
    {
        $core = [
            ['discovery', 'Kick-off call and confirm goals', 0],
            ['discovery', 'Collect logins: domain, hosting, existing site', 2],
            ['planning', 'Approve sitemap and page list', 5],
            ['planning', 'Approve scope document', 7],
            ['design', 'Homepage design', 12],
            ['design', 'Inner page design', 16],
            ['design', 'Client design approval', 19],
            ['content', 'Collect texts, logo and photos from client', 14],
            ['content', 'Write or edit page copy', 21],
            ['development', 'Set up WordPress on staging', 18],
            ['development', 'Build pages', 26],
            ['development', 'Forms, analytics and SEO basics', 28],
            ['review', 'Internal QA: mobile, speed, links, forms', 31],
            ['review', 'Client review round', 34],
            ['launch', 'Go live and point the domain', 37],
            ['launch', 'Post-launch checks and backups', 38],
            ['aftercare', 'Training session with client', 40],
            ['aftercare', 'Offer a maintenance plan', 45],
        ];
        $store = [
            ['planning', 'Confirm products, shipping zones and taxes', 7],
            ['development', 'Install and configure WooCommerce', 20],
            ['development', 'Set up payments (test mode first)', 24],
            ['content', 'Import products and photos', 26],
            ['review', 'Test orders end to end', 33],
        ];
        $redesign = [
            ['discovery', 'Audit the current site (speed, SEO, content)', 3],
            ['planning', 'Plan redirects from old URLs', 8],
            ['launch', 'Check redirects and Search Console after launch', 39],
        ];
        $landing = [
            ['discovery', 'Kick-off call and confirm the offer', 0],
            ['planning', 'Approve page outline and call to action', 3],
            ['design', 'Page design and approval', 7],
            ['content', 'Final copy and images', 8],
            ['development', 'Build page, form and tracking', 11],
            ['review', 'QA and client review', 13],
            ['launch', 'Go live', 15],
        ];

        return [
            self::type('business_website', 'Business website', 'A multi-page website for a business.', $core),
            self::type('ecommerce', 'Online store', 'A WooCommerce store with products and payments.', self::merge($core, $store)),
            self::type('redesign', 'Website redesign', 'A rebuild of an existing website, keeping its search ranking.', self::merge($core, $redesign)),
            self::type('landing_page', 'Landing page', 'A single page for a campaign or offer.', $landing),
        ];
    }

    /**
     * @param list<array{0: string, 1: string, 2: int}> $tasks
     * @return array{key: string, name: string, description: string, template: Template}
     */
    private static function type(string $key, string $name, string $description, array $tasks): array
    {
        return [
            'key' => $key,
            'name' => $name,
            'description' => $description,
            'template' => [
                'stages' => self::STAGES,
                'tasks' => array_values(array_map(
                    static fn (array $t): array => ['stage' => $t[0], 'title' => $t[1], 'offset_days' => $t[2]],
                    $tasks
                )),
            ],
        ];
    }

    /**
     * Adds extra tasks, keeping the list ordered by stage then offset.
     *
     * @param list<array{0: string, 1: string, 2: int}> $base
     * @param list<array{0: string, 1: string, 2: int}> $extra
     * @return list<array{0: string, 1: string, 2: int}>
     */
    private static function merge(array $base, array $extra): array
    {
        $order = array_flip(array_column(self::STAGES, 'key'));
        $all = array_merge($base, $extra);
        usort($all, static fn (array $a, array $b): int => [$order[$a[0]], $a[2]] <=> [$order[$b[0]], $b[2]]);

        return $all;
    }
}
