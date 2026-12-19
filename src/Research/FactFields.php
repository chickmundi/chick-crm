<?php

declare(strict_types=1);

namespace ChickCRM\Research;

/**
 * The facts research may record about a business. Each field has a topic (for grouping in the
 * review queue), a kind (how its value is checked), whether several values may be accepted
 * (services, social profiles) and, for some, the client field an accepted value fills in.
 */
final class FactFields
{
    /** @var array<string, array{label: string, group: string, kind: string, multi: bool, client?: string, platform?: list<string>, private?: bool}> */
    private const FIELDS = [
        'business.name' => ['label' => 'Business name', 'group' => 'identity', 'kind' => 'text', 'multi' => false],
        'business.legal_name' => ['label' => 'Legal name', 'group' => 'identity', 'kind' => 'text', 'multi' => false, 'client' => 'legal_name'],
        'business.industry' => ['label' => 'Industry', 'group' => 'identity', 'kind' => 'text', 'multi' => false, 'client' => 'industry'],
        'business.description' => ['label' => 'What the business does', 'group' => 'identity', 'kind' => 'longtext', 'multi' => false],
        'business.founded' => ['label' => 'Founded', 'group' => 'identity', 'kind' => 'text', 'multi' => false],
        'business.size' => ['label' => 'Team size', 'group' => 'identity', 'kind' => 'text', 'multi' => false],
        'business.services' => ['label' => 'Service or product', 'group' => 'offer', 'kind' => 'text', 'multi' => true],
        'business.service_areas' => ['label' => 'Service area', 'group' => 'offer', 'kind' => 'text', 'multi' => true],
        'business.audience' => ['label' => 'Target customers', 'group' => 'offer', 'kind' => 'text', 'multi' => true],
        'business.differentiators' => ['label' => 'Selling point', 'group' => 'offer', 'kind' => 'text', 'multi' => true],
        'business.claims' => ['label' => 'Award, certification or claim', 'group' => 'offer', 'kind' => 'text', 'multi' => true],
        'business.hours' => ['label' => 'Opening hours', 'group' => 'contact', 'kind' => 'text', 'multi' => false],
        'contact.phone' => ['label' => 'Phone', 'group' => 'contact', 'kind' => 'text', 'multi' => false, 'client' => 'phone'],
        'contact.email' => ['label' => 'Email', 'group' => 'contact', 'kind' => 'email', 'multi' => false, 'client' => 'email'],
        'contact.address' => ['label' => 'Street address', 'group' => 'contact', 'kind' => 'text', 'multi' => false, 'client' => 'address_line'],
        'location.city' => ['label' => 'City', 'group' => 'contact', 'kind' => 'text', 'multi' => false, 'client' => 'city'],
        'location.region' => ['label' => 'Province / region', 'group' => 'contact', 'kind' => 'text', 'multi' => false, 'client' => 'region'],
        'location.country' => ['label' => 'Country (2 letters)', 'group' => 'contact', 'kind' => 'country', 'multi' => false, 'client' => 'country'],
        'website.url' => ['label' => 'Official website', 'group' => 'website', 'kind' => 'url', 'multi' => false, 'client' => 'website_url'],
        'website.platform' => ['label' => 'Website platform (CMS)', 'group' => 'website', 'kind' => 'text', 'multi' => false],
        'website.issue' => ['label' => 'Website problem', 'group' => 'website', 'kind' => 'text', 'multi' => true],
        'brand.colors' => ['label' => 'Brand colours', 'group' => 'brand', 'kind' => 'text', 'multi' => false],
        'brand.tone' => ['label' => 'Tone of voice', 'group' => 'brand', 'kind' => 'text', 'multi' => false],
        'brand.logo_url' => ['label' => 'Logo file', 'group' => 'brand', 'kind' => 'url', 'multi' => false],
        'reviews.summary' => ['label' => 'Reviews summary', 'group' => 'reputation', 'kind' => 'text', 'multi' => false],
        'reviews.rating' => ['label' => 'Average rating', 'group' => 'reputation', 'kind' => 'text', 'multi' => true],
        'social.facebook' => ['label' => 'Facebook', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['facebook.com', 'fb.com']],
        'social.instagram' => ['label' => 'Instagram', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['instagram.com']],
        'social.linkedin' => ['label' => 'LinkedIn', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['linkedin.com']],
        'social.tiktok' => ['label' => 'TikTok', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['tiktok.com']],
        'social.youtube' => ['label' => 'YouTube', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['youtube.com']],
        'social.x' => ['label' => 'X (Twitter)', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['x.com', 'twitter.com']],
        'social.pinterest' => ['label' => 'Pinterest', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['pinterest.com', 'pinterest.ca']],
        'social.google_business' => ['label' => 'Google Business Profile', 'group' => 'social', 'kind' => 'social', 'multi' => false, 'platform' => ['google.com', 'g.page', 'goo.gl', 'maps.app.goo.gl']],
        // The project itself: only the client can say, so web research never records these.
        'project.goals' => ['label' => 'Goals for the new website', 'group' => 'project', 'kind' => 'longtext', 'multi' => false, 'private' => true],
        'project.pages' => ['label' => 'Page wanted', 'group' => 'project', 'kind' => 'text', 'multi' => true, 'private' => true],
        'project.features' => ['label' => 'Feature wanted', 'group' => 'project', 'kind' => 'text', 'multi' => true, 'private' => true],
        'project.languages' => ['label' => 'Website languages', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.inspiration' => ['label' => 'Website they like', 'group' => 'project', 'kind' => 'url', 'multi' => true, 'private' => true],
        'project.content' => ['label' => 'Texts and photos', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.domain' => ['label' => 'Domain name', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.hosting' => ['label' => 'Current hosting provider', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.budget' => ['label' => 'Budget range', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.deadline' => ['label' => 'Ideal launch date', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.decision_maker' => ['label' => 'Who approves the website', 'group' => 'project', 'kind' => 'text', 'multi' => false, 'private' => true],
        'project.notes' => ['label' => 'Anything else from the client', 'group' => 'project', 'kind' => 'longtext', 'multi' => false, 'private' => true],
    ];

    public const GROUPS = [
        'identity' => 'Identity',
        'offer' => 'Services and customers',
        'contact' => 'Contact and location',
        'website' => 'Website',
        'brand' => 'Brand',
        'reputation' => 'Reputation',
        'social' => 'Social profiles',
        'project' => 'Website project',
    ];

    public static function exists(string $key): bool
    {
        return isset(self::FIELDS[$key]);
    }

    /** Whether web research may record this field (project details come only from the client). */
    public static function researchable(string $key): bool
    {
        return isset(self::FIELDS[$key]) && empty(self::FIELDS[$key]['private']);
    }

    /** @return array{label: string, group: string, kind: string, multi: bool, client?: string, platform?: list<string>, private?: bool}|null */
    public static function get(string $key): ?array
    {
        return self::FIELDS[$key] ?? null;
    }

    /** @return array<string, array{label: string, group: string, kind: string, multi: bool, client?: string, platform?: list<string>, private?: bool}> */
    public static function all(): array
    {
        return self::FIELDS;
    }

    /**
     * Checks and normalizes a value for a field. Social profiles must be a link on that platform:
     * nothing is guessed from a business name.
     *
     * @return array{0: ?string, 1: ?string} [normalized value, error]
     */
    public static function normalize(string $key, string $value): array
    {
        $field = self::FIELDS[$key] ?? null;
        if ($field === null) {
            return [null, 'Unknown field.'];
        }
        $value = trim(preg_replace('/[ \t]+/', ' ', strip_tags($value)) ?? '');
        if ($value === '') {
            return [null, 'Empty value.'];
        }
        $max = $field['kind'] === 'longtext' ? 4000 : 500;
        if (mb_strlen($value) > $max) {
            return [null, sprintf('Longer than %d characters.', $max)];
        }

        switch ($field['kind']) {
            case 'email':
                $email = strtolower($value);
                return filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? [$email, null] : [null, 'Not an email address.'];
            case 'country':
                return preg_match('/^[A-Za-z]{2}$/', $value) === 1 ? [strtoupper($value), null] : [null, 'Use a 2-letter country code like CA.'];
            case 'url':
            case 'social':
                $url = self::normalizeUrl($value);
                if ($url === null) {
                    return [null, 'Not a web address (http or https).'];
                }
                $platform = isset($field['platform']) ? (array) $field['platform'] : [];
                if ($field['kind'] === 'social' && !self::hostMatches((string) parse_url($url, PHP_URL_HOST), $platform)) {
                    return [null, sprintf('Must be a link on %s.', implode(' or ', $platform))];
                }
                return [$url, null];
            default:
                return [$value, null];
        }
    }

    public static function normalizeUrl(string $value): ?string
    {
        $value = trim($value);
        if (preg_match('#^https?://#i', $value) !== 1) {
            return null;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['host']) || !str_contains($parts['host'], '.') || isset($parts['user'])) {
            return null;
        }

        return strtolower($parts['scheme'] ?? 'https') . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '')
            . (isset($parts['query']) ? '?' . $parts['query'] : '');
    }

    /** @param list<string> $domains */
    public static function hostMatches(string $host, array $domains): bool
    {
        $host = strtolower($host);
        foreach ($domains as $domain) {
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                return true;
            }
        }

        return false;
    }
}
