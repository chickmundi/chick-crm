<?php

declare(strict_types=1);

namespace ChickCRM;

use ChickCRM\Admin\AppPage;
use ChickCRM\Auth\Roles;
use ChickCRM\Database\Migrator;
use ChickCRM\Mcp\Router as McpRouter;
use ChickCRM\Reports\ReportPage;
use ChickCRM\Discovery\FormPage as DiscoveryFormPage;
use ChickCRM\Rest\AccountController;
use ChickCRM\Rest\ActivitiesController;
use ChickCRM\Rest\ClientsController;
use ChickCRM\Rest\ConnectionsController;
use ChickCRM\Rest\ContactsController;
use ChickCRM\Rest\DealsController;
use ChickCRM\Rest\DiscoveryController;
use ChickCRM\Rest\FinanceController;
use ChickCRM\Finance\PrintPage as FinancePrintPage;
use ChickCRM\Rest\ProjectsController;
use ChickCRM\Rest\PromptsController;
use ChickCRM\Rest\ReportsController;
use ChickCRM\Rest\ResearchController;
use ChickCRM\Rest\TodayController;
use ChickCRM\Rest\WebsiteController;
use ChickCRM\Security\Hardening;
use ChickCRM\Security\HostGuard;
use ChickCRM\Security\LoginFlow;
use ChickCRM\Website\Crawler;
use ChickCRM\Website\PageSpeed;

/**
 * Wires the modules together. Each module registers its own hooks.
 */
final class Plugin
{
    private static ?Plugin $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    public function boot(): void
    {
        (new HostGuard())->register();

        // Run pending migrations after a plugin update without needing re-activation.
        if (get_option(Migrator::OPTION_VERSION) !== Migrator::latestVersion()) {
            (new Migrator())->migrate();
        }

        (new Hardening())->register();
        (new LoginFlow())->register();
        add_filter('rest_pre_dispatch', [AccountController::class, 'gate'], 10, 3);
        (new AppPage())->register();
        (new McpRouter())->register();
        (new ReportPage())->register();
        (new DiscoveryFormPage())->register();
        (new FinancePrintPage())->register();
        (new Crawler())->register();
        (new PageSpeed())->register();

        add_action('rest_api_init', static function (): void {
            (new ClientsController())->registerRoutes();
            (new ContactsController())->registerRoutes();
            (new DealsController())->registerRoutes();
            (new ActivitiesController())->registerRoutes();
            (new ProjectsController())->registerRoutes();
            (new TodayController())->registerRoutes();
            (new AccountController())->registerRoutes();
            (new ResearchController())->registerRoutes();
            (new WebsiteController())->registerRoutes();
            (new ConnectionsController())->registerRoutes();
            (new ReportsController())->registerRoutes();
            (new DiscoveryController())->registerRoutes();
            (new FinanceController())->registerRoutes();
            (new PromptsController())->registerRoutes();
        });
    }

    public static function activate(): void
    {
        (new Migrator())->migrate();
        Roles::install();
        AppPage::addRewriteRules();
        flush_rewrite_rules();
    }

    public static function deactivate(): void
    {
        // Data and roles are kept on deactivation. Removal is a separate, explicit workflow.
        flush_rewrite_rules();
    }
}
