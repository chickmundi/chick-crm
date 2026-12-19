<?php

declare(strict_types=1);

namespace ChickCRM\Reports;

/**
 * The fixed wording of generated reports, in English and French (many clients are in Quebec).
 * Only labels and sentence frames live here: every fact in a report comes from verified data.
 */
final class ReportText
{
    public const LANGUAGES = ['en', 'fr'];

    private const TEXT = [
        'title' => ['en' => 'Research report: %s', 'fr' => 'Rapport de recherche : %s'],
        'section.summary' => ['en' => 'About the business', 'fr' => "À propos de l'entreprise"],
        'section.offer' => ['en' => 'Services and customers', 'fr' => 'Services et clientèle'],
        'section.contact' => ['en' => 'Contact and location', 'fr' => 'Coordonnées et emplacement'],
        'section.presence' => ['en' => 'Online presence and reputation', 'fr' => 'Présence en ligne et réputation'],
        'section.website' => ['en' => 'Website check', 'fr' => 'Analyse du site web'],
        'section.speed' => ['en' => 'Website speed', 'fr' => 'Vitesse du site web'],
        'section.competitors' => ['en' => 'Competitors', 'fr' => 'Concurrents'],
        'section.recommendations' => ['en' => 'Recommendations', 'fr' => 'Recommandations'],
        'section.open_questions' => ['en' => 'To confirm with the client', 'fr' => 'À confirmer avec le client'],
        'section.notes' => ['en' => 'Notes', 'fr' => 'Notes'],

        'none.summary' => ['en' => 'No verified description of the business yet.', 'fr' => "Aucune description vérifiée de l'entreprise pour l'instant."],
        'none.offer' => ['en' => 'No verified services or customers yet.', 'fr' => 'Aucun service ni clientèle vérifiés pour l’instant.'],
        'none.contact' => ['en' => 'No verified contact details yet.', 'fr' => 'Aucune coordonnée vérifiée pour l’instant.'],
        'none.presence' => ['en' => 'No verified social profile or review data. Ask the client which profiles they use.', 'fr' => 'Aucun profil social ni avis vérifié. Demander au client quels profils il utilise.'],
        'none.website' => ['en' => 'The website has not been read yet.', 'fr' => "Le site web n'a pas encore été analysé."],
        'none.speed' => ['en' => 'Speed has not been measured yet.', 'fr' => "La vitesse n'a pas encore été mesurée."],
        'none.competitors' => ['en' => 'No competitors confirmed yet.', 'fr' => 'Aucun concurrent confirmé pour l’instant.'],
        'none.recommendations' => ['en' => 'No problems found in the data collected so far.', 'fr' => 'Aucun problème relevé dans les données recueillies jusqu’ici.'],
        'none.open_questions' => ['en' => 'Nothing left to confirm.', 'fr' => 'Rien à confirmer.'],

        'pages_read' => ['en' => '%1$d pages read on %2$s. %3$d problems, %4$d warnings, %5$d things done well.', 'fr' => '%1$d pages analysées le %2$s. %3$d problèmes, %4$d avertissements, %5$d points positifs.'],
        'platform' => ['en' => 'Built with: %s', 'fr' => 'Plateforme : %s'],
        'level.problem' => ['en' => 'Problem', 'fr' => 'Problème'],
        'level.warning' => ['en' => 'Warning', 'fr' => 'Avertissement'],
        'level.good' => ['en' => 'Done well', 'fr' => 'Point positif'],
        'speed.line' => ['en' => '%1$s: performance %2$s/100, accessibility %3$s/100, SEO %4$s/100, best practices %5$s/100 (measured %6$s).', 'fr' => '%1$s : performance %2$s/100, accessibilité %3$s/100, SEO %4$s/100, bonnes pratiques %5$s/100 (mesuré le %6$s).'],
        'speed.mobile' => ['en' => 'Phone', 'fr' => 'Mobile'],
        'speed.desktop' => ['en' => 'Computer', 'fr' => 'Ordinateur'],
        'speed.fix' => ['en' => 'Biggest slowdowns on phones:', 'fr' => 'Principaux ralentissements sur mobile :'],
        'competitor.site' => ['en' => 'website', 'fr' => 'site web'],

        'rec.https' => ['en' => 'Move the whole site to HTTPS so browsers stop showing it as "Not secure".', 'fr' => 'Passer tout le site en HTTPS pour que les navigateurs cessent de l’afficher « Non sécurisé ».'],
        'rec.broken_pages' => ['en' => 'Fix or redirect the pages that return an error.', 'fr' => 'Corriger ou rediriger les pages qui renvoient une erreur.'],
        'rec.title_missing' => ['en' => 'Give every page a clear title that names the service and the city.', 'fr' => 'Donner à chaque page un titre clair qui nomme le service et la ville.'],
        'rec.title_length' => ['en' => 'Rewrite page titles to between 30 and 60 characters.', 'fr' => 'Réécrire les titres de page entre 30 et 60 caractères.'],
        'rec.title_duplicate' => ['en' => 'Give each page its own title.', 'fr' => 'Donner à chaque page un titre distinct.'],
        'rec.description_missing' => ['en' => 'Write a meta description for each page to improve how it shows in Google.', 'fr' => 'Rédiger une méta-description pour chaque page afin d’améliorer son affichage dans Google.'],
        'rec.description_duplicate' => ['en' => 'Give each page its own meta description.', 'fr' => 'Donner à chaque page une méta-description distincte.'],
        'rec.viewport' => ['en' => 'Make every page adapt to phones (responsive layout).', 'fr' => 'Adapter chaque page aux téléphones (mise en page responsive).'],
        'rec.lang' => ['en' => 'Declare the page language so search engines and screen readers handle it correctly.', 'fr' => 'Déclarer la langue des pages pour les moteurs de recherche et les lecteurs d’écran.'],
        'rec.schema' => ['en' => 'Add LocalBusiness structured data (name, address, phone, hours) for richer Google results.', 'fr' => 'Ajouter des données structurées LocalBusiness (nom, adresse, téléphone, heures) pour de meilleurs résultats Google.'],
        'rec.alt_text' => ['en' => 'Add alt text to images for accessibility and image search.', 'fr' => 'Ajouter un texte alternatif aux images pour l’accessibilité et la recherche d’images.'],
        'rec.thin_content' => ['en' => 'Expand the pages that have very little text.', 'fr' => 'Étoffer les pages qui contiennent très peu de texte.'],
        'rec.contact_form' => ['en' => 'Add a contact or quote request form.', 'fr' => 'Ajouter un formulaire de contact ou de demande de soumission.'],
        'rec.robots' => ['en' => 'Add a robots.txt file.', 'fr' => 'Ajouter un fichier robots.txt.'],
        'rec.sitemap' => ['en' => 'Publish an XML sitemap and submit it to Google Search Console.', 'fr' => 'Publier un plan de site XML et le soumettre à Google Search Console.'],
        'rec.speed' => ['en' => 'Speed up the site on phones: it scores %d/100.', 'fr' => 'Accélérer le site sur mobile : il obtient %d/100.'],
        'rec.no_site' => ['en' => 'The business has no known website yet: a new site is the first step.', 'fr' => "L'entreprise n'a pas de site web connu : un nouveau site est la première étape."],

        'src.website_read' => ['en' => 'Website read by Chick CRM, %s', 'fr' => 'Site web analysé par Chick CRM, %s'],
        'src.pagespeed' => ['en' => 'Google PageSpeed Insights, %s', 'fr' => 'Google PageSpeed Insights, %s'],
        'src.places' => ['en' => 'Google Maps listing', 'fr' => 'Fiche Google Maps'],
        'src.user' => ['en' => 'Confirmed by Chick Service', 'fr' => 'Confirmé par Chick Service'],
        'src.wizard' => ['en' => 'Answer from the client', 'fr' => 'Réponse du client'],
        'src.page' => ['en' => 'Web page on %s', 'fr' => 'Page web sur %s'],
    ];

    /** French labels for the fact fields a report shows (English comes from FactFields). */
    private const FIELD_FR = [
        'business.legal_name' => 'Raison sociale',
        'business.industry' => 'Secteur',
        'business.description' => 'Activité',
        'business.founded' => 'Fondée en',
        'business.size' => "Taille de l'équipe",
        'business.services' => 'Services ou produits',
        'business.service_areas' => 'Territoire desservi',
        'business.audience' => 'Clientèle cible',
        'business.differentiators' => 'Points forts',
        'business.claims' => 'Prix, certifications ou mentions',
        'business.hours' => "Heures d'ouverture",
        'contact.phone' => 'Téléphone',
        'contact.email' => 'Courriel',
        'contact.address' => 'Adresse',
        'location.city' => 'Ville',
        'location.region' => 'Province / région',
        'location.country' => 'Pays',
        'website.url' => 'Site web officiel',
        'website.platform' => 'Plateforme du site',
        'website.issue' => 'Problème du site',
        'brand.colors' => 'Couleurs de la marque',
        'brand.tone' => 'Ton',
        'brand.logo_url' => 'Fichier du logo',
        'reviews.summary' => 'Résumé des avis',
        'reviews.rating' => 'Note moyenne',
        'social.google_business' => 'Fiche d’établissement Google',
        'social.any' => 'Profils sociaux',
    ];

    public static function field(string $key, string $lang, string $english): string
    {
        return $lang === 'fr' ? (self::FIELD_FR[$key] ?? $english) : $english;
    }

    public static function get(string $key, string $lang): string
    {
        $entry = self::TEXT[$key] ?? null;
        if ($entry === null) {
            return $key;
        }

        return $entry[$lang] ?? $entry['en'];
    }

    public static function has(string $key): bool
    {
        return isset(self::TEXT[$key]);
    }

    public static function language(mixed $value): string
    {
        return is_string($value) && in_array($value, self::LANGUAGES, true) ? $value : 'en';
    }
}
