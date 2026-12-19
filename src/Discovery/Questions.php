<?php

declare(strict_types=1);

namespace ChickCRM\Discovery;

use ChickCRM\Research\FactFields;

/**
 * The discovery questions, in French and English, and the rule that picks them: a question is
 * asked only when the CRM has no verified answer and the client record is empty for it. What
 * research found but nobody confirmed yet is shown as a suggestion the client can correct.
 *
 * Kinds: text, longtext, email, url, lines (one answer per line), choice (one option or "other"),
 * choices (several options and/or "other").
 */
final class Questions
{
    /** Pseudo field for social profile links: each link is filed under its platform. */
    public const SOCIAL = 'social';

    /** @var array<string, array{kind: string, en: array{0: string, 1: string}, fr: array{0: string, 1: string}, options?: array{en: list<string>, fr: list<string>}}> */
    private const QUESTIONS = [
        'business.description' => ['kind' => 'longtext',
            'en' => ['Describe your business in a few sentences', 'What you do, for whom, and since when.'],
            'fr' => ['Décrivez votre entreprise en quelques phrases', 'Ce que vous faites, pour qui, et depuis quand.']],
        'business.services' => ['kind' => 'lines',
            'en' => ['Your main services or products', 'One per line.'],
            'fr' => ['Vos principaux services ou produits', 'Un par ligne.']],
        'business.audience' => ['kind' => 'lines',
            'en' => ['Who are your ideal customers?', 'One type of customer per line.'],
            'fr' => ['Qui sont vos clients idéaux ?', 'Un type de client par ligne.']],
        'business.service_areas' => ['kind' => 'lines',
            'en' => ['Which areas do you serve?', 'Cities or regions, one per line.'],
            'fr' => ['Quels territoires desservez-vous ?', 'Villes ou régions, une par ligne.']],
        'business.differentiators' => ['kind' => 'lines',
            'en' => ['What sets you apart from your competitors?', 'One point per line.'],
            'fr' => ['Qu’est-ce qui vous distingue de vos concurrents ?', 'Un point par ligne.']],
        'contact.phone' => ['kind' => 'text', 'en' => ['Business phone number', ''], 'fr' => ['Téléphone de l’entreprise', '']],
        'contact.email' => ['kind' => 'email', 'en' => ['Business email address', 'The one customers should use.'], 'fr' => ['Courriel de l’entreprise', 'Celui que vos clients doivent utiliser.']],
        'contact.address' => ['kind' => 'text', 'en' => ['Street address', 'Leave empty if customers do not visit you.'], 'fr' => ['Adresse', 'Laissez vide si vos clients ne se déplacent pas chez vous.']],
        'business.hours' => ['kind' => 'text', 'en' => ['Opening hours', 'For example: Mon–Fri 9:00–17:00.'], 'fr' => ['Heures d’ouverture', 'Par exemple : lun–ven 9 h – 17 h.']],
        'website.url' => ['kind' => 'url', 'en' => ['Your current website, if you have one', ''], 'fr' => ['Votre site web actuel, si vous en avez un', '']],
        self::SOCIAL => ['kind' => 'lines',
            'en' => ['Links to your social media pages', 'Facebook, Instagram, LinkedIn, TikTok, YouTube, Google… one link per line.'],
            'fr' => ['Liens vers vos pages de réseaux sociaux', 'Facebook, Instagram, LinkedIn, TikTok, YouTube, Google… un lien par ligne.']],
        'brand.colors' => ['kind' => 'text', 'en' => ['Brand colours', 'Names or codes, if you have them.'], 'fr' => ['Couleurs de votre marque', 'Noms ou codes, si vous les avez.']],
        'brand.logo_url' => ['kind' => 'url', 'en' => ['Link to your logo file', 'A Google Drive, Dropbox or website link. You can also email it to us.'], 'fr' => ['Lien vers votre logo', 'Un lien Google Drive, Dropbox ou de site web. Vous pouvez aussi nous l’envoyer par courriel.']],
        'brand.tone' => ['kind' => 'text', 'en' => ['How should your website sound?', 'For example: warm and simple, or expert and formal.'], 'fr' => ['Quel ton souhaitez-vous pour votre site ?', 'Par exemple : chaleureux et simple, ou expert et formel.']],
        'project.goals' => ['kind' => 'longtext', 'en' => ['What should the new website achieve?', 'More calls, online bookings, sales, a more professional image…'], 'fr' => ['Qu’attendez-vous du nouveau site ?', 'Plus d’appels, des réservations en ligne, des ventes, une image plus professionnelle…']],
        'project.pages' => ['kind' => 'lines', 'en' => ['Pages you would like', 'One per line, for example: Home, Services, About, Contact.'], 'fr' => ['Pages souhaitées', 'Une par ligne, par exemple : Accueil, Services, À propos, Contact.']],
        'project.features' => ['kind' => 'choices', 'en' => ['Features you need', 'Tick all that apply.'], 'fr' => ['Fonctionnalités souhaitées', 'Cochez tout ce qui s’applique.'],
            'options' => [
                'en' => ['Contact form', 'Quote request form', 'Online booking', 'Online store', 'Blog or news', 'Photo gallery', 'Customer reviews', 'Newsletter sign-up'],
                'fr' => ['Formulaire de contact', 'Demande de soumission', 'Réservation en ligne', 'Boutique en ligne', 'Blogue ou nouvelles', 'Galerie photos', 'Avis clients', 'Inscription à l’infolettre'],
            ]],
        'project.languages' => ['kind' => 'choice', 'en' => ['Website languages', ''], 'fr' => ['Langues du site', ''],
            'options' => ['en' => ['French', 'English', 'French and English'], 'fr' => ['Français', 'Anglais', 'Français et anglais']]],
        'project.inspiration' => ['kind' => 'lines', 'en' => ['Websites you like', 'Links, one per line. Tell us what you like in “Anything else” below.'], 'fr' => ['Sites web que vous aimez', 'Des liens, un par ligne. Dites-nous ce qui vous plaît dans « Autre chose » plus bas.']],
        'project.content' => ['kind' => 'choice', 'en' => ['Texts and photos for the site', ''], 'fr' => ['Textes et photos du site', ''],
            'options' => ['en' => ['I have them ready', 'I have some of them', 'I need help writing and finding them'], 'fr' => ['Je les ai déjà', 'J’en ai une partie', 'J’ai besoin d’aide pour les rédiger et les trouver']]],
        'project.domain' => ['kind' => 'text', 'en' => ['Domain name', 'For example: mybusiness.ca. Leave empty if you do not have one.'], 'fr' => ['Nom de domaine', 'Par exemple : monentreprise.ca. Laissez vide si vous n’en avez pas.']],
        'project.hosting' => ['kind' => 'text', 'en' => ['Who hosts your current website or email?', 'The company name only. Never write passwords in this form.'], 'fr' => ['Qui héberge votre site ou vos courriels actuels ?', 'Le nom de l’entreprise seulement. N’écrivez jamais de mot de passe dans ce formulaire.']],
        'project.budget' => ['kind' => 'text', 'en' => ['Budget range for the website', 'An approximate range is enough.'], 'fr' => ['Budget approximatif pour le site', 'Une fourchette suffit.']],
        'project.deadline' => ['kind' => 'text', 'en' => ['Ideal launch date', ''], 'fr' => ['Date de mise en ligne souhaitée', '']],
        'project.decision_maker' => ['kind' => 'text', 'en' => ['Who will approve the website?', 'Name and role.'], 'fr' => ['Qui approuvera le site ?', 'Nom et rôle.']],
        'project.notes' => ['kind' => 'longtext', 'en' => ['Anything else we should know?', ''], 'fr' => ['Autre chose à nous dire ?', '']],
    ];

    public const MAX_LINES = 20;

    /** @return list<string> Every question key, in form order. */
    public static function keys(): array
    {
        return array_keys(self::QUESTIONS);
    }

    public static function exists(string $key): bool
    {
        return isset(self::QUESTIONS[$key]);
    }

    /**
     * @return array{key: string, kind: string, label: string, help: string, options: list<string>}
     */
    public static function describe(string $key, string $lang): array
    {
        $q = self::QUESTIONS[$key];
        $lang = $lang === 'en' ? 'en' : 'fr';

        return ['key' => $key, 'kind' => $q['kind'], 'label' => $q[$lang][0], 'help' => $q[$lang][1], 'options' => $q['options'][$lang] ?? []];
    }

    /**
     * Picks the questions still open for a client.
     *
     * @param array<string, mixed> $client
     * @param list<array<string, mixed>> $facts Current facts for the client, any status
     * @return list<array{key: string, suggestion: ?string}>
     */
    public static function pick(array $client, array $facts): array
    {
        $verified = [];
        $suggested = [];
        foreach ($facts as $fact) {
            if (!empty($fact['superseded_by'])) {
                continue;
            }
            $key = (string) $fact['field_key'];
            $slot = str_starts_with($key, 'social.') ? self::SOCIAL : $key;
            if (($fact['status'] ?? '') === 'verified') {
                $verified[$slot] = true;
            } elseif (($fact['status'] ?? '') === 'unverified' && !empty($fact['source_url'])) {
                // Found on a real page but not confirmed: offer it as a suggestion (never AI guesses).
                $suggested[$slot][(string) $fact['value']] = true;
            }
        }

        $open = [];
        foreach (self::keys() as $key) {
            if (isset($verified[$key])) {
                continue;
            }
            $clientField = FactFields::get($key)['client'] ?? null;
            if ($clientField !== null && trim((string) ($client[$clientField] ?? '')) !== '') {
                continue;
            }
            $values = array_keys($suggested[$key] ?? []);
            $kind = self::QUESTIONS[$key]['kind'];
            $suggestion = $values === [] ? null : ($kind === 'lines' ? implode("\n", array_slice($values, 0, self::MAX_LINES)) : (string) $values[0]);
            $open[] = ['key' => $key, 'suggestion' => $suggestion];
        }

        return $open;
    }

    /**
     * Turns the raw form input for one question into fact values (field key => list of values),
     * or an error message in the form's language.
     *
     * @param mixed $raw String, or list of strings for "choices"
     * @return array{0: array<string, list<string>>, 1: ?string}
     */
    public static function answer(string $key, mixed $raw, string $other, string $lang): array
    {
        $kind = self::QUESTIONS[$key]['kind'];
        $fr = $lang !== 'en';
        $values = [];
        if ($kind === 'choices' || $kind === 'choice') {
            $options = self::describe($key, $fr ? 'fr' : 'en')['options'];
            $picked = $kind === 'choices' ? (is_array($raw) ? $raw : []) : [is_string($raw) ? $raw : ''];
            foreach ($picked as $p) {
                if (is_string($p) && in_array($p, $options, true)) {
                    $values[] = $p;
                }
            }
            $other = trim($other);
            if ($other !== '') {
                $values[] = $other;
            }
            if ($kind === 'choice') {
                $values = array_slice($values, -1);
            }
        } elseif ($kind === 'lines') {
            $lines = array_values(array_filter(array_map('trim', explode("\n", is_string($raw) ? $raw : '')), static fn (string $l): bool => $l !== ''));
            if (count($lines) > self::MAX_LINES) {
                return [[], $fr ? sprintf('%d lignes au maximum.', self::MAX_LINES) : sprintf('%d lines at most.', self::MAX_LINES)];
            }
            $values = $lines;
        } else {
            $value = trim(is_string($raw) ? $raw : '');
            if ($value !== '') {
                $values[] = $value;
            }
        }

        $out = [];
        foreach ($values as $value) {
            $field = $key;
            if ($key === self::SOCIAL || $kind === 'url' || $key === 'project.inspiration') {
                if (preg_match('#^https?://#i', $value) !== 1) {
                    $value = 'https://' . $value;
                }
            }
            if ($key === self::SOCIAL) {
                $field = self::socialField($value);
                if ($field === null) {
                    return [[], $fr ? 'Ce lien ne correspond à aucun réseau social connu : ' . mb_substr($value, 0, 80) : 'This link is not on a known social network: ' . mb_substr($value, 0, 80)];
                }
            }
            [$normalized, $error] = FactFields::normalize($field, $value);
            if ($normalized === null) {
                return [[], self::translateError((string) $error, $fr)];
            }
            $out[$field][] = $normalized;
        }

        return [$out, null];
    }

    public static function socialField(string $url): ?string
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        foreach (FactFields::all() as $key => $field) {
            if ($field['kind'] === 'social' && FactFields::hostMatches($host, isset($field['platform']) ? (array) $field['platform'] : [])) {
                return $key;
            }
        }

        return null;
    }

    private static function translateError(string $error, bool $fr): string
    {
        if (!$fr) {
            return $error;
        }

        return match (true) {
            str_starts_with($error, 'Not an email') => 'Ce n’est pas une adresse courriel valide.',
            str_starts_with($error, 'Not a web address') => 'Ce n’est pas une adresse web valide.',
            str_starts_with($error, 'Longer than') => 'Réponse trop longue.',
            default => 'Réponse non valide.',
        };
    }
}
