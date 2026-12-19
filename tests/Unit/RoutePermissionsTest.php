<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Rest\AccountController;
use ChickCRM\Rest\ActivitiesController;
use ChickCRM\Rest\ClientsController;
use ChickCRM\Rest\ConnectionsController;
use ChickCRM\Rest\ContactsController;
use ChickCRM\Rest\DealsController;
use ChickCRM\Rest\DiscoveryController;
use ChickCRM\Rest\FinanceController;
use ChickCRM\Rest\ProjectsController;
use ChickCRM\Rest\PromptsController;
use ChickCRM\Rest\ReportsController;
use ChickCRM\Rest\ResearchController;
use ChickCRM\Rest\TodayController;
use ChickCRM\Rest\WebsiteController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/wp-rest-stubs.php';

/**
 * Every REST route must refuse a user without the right capability.
 */
final class RoutePermissionsTest extends TestCase
{
    /** Routes any CRM user may read: they only return what the user's other capabilities allow. */
    private const ACCESS_ONLY = ['/today', '/team'];

    /** @var list<array{route: string, methods: string, permission: callable}> */
    private static array $endpoints = [];

    /** @var list<array<string, mixed>> */
    private static array $selfService = [];

    public static function setUpBeforeClass(): void
    {
        $GLOBALS['ccrm_test_routes'] = [];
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
        (new PromptsController())->registerRoutes();
        (new FinanceController())->registerRoutes();

        foreach ($GLOBALS['ccrm_test_routes'] as $route) {
            if (str_starts_with($route['route'], '/me/')) {
                // The user's own account security: any CRM user, read and write. Tested separately.
                self::$selfService[] = $route;
                continue;
            }
            $handlers = isset($route['args']['methods']) ? [$route['args']] : $route['args'];
            foreach ($handlers as $handler) {
                self::$endpoints[] = [
                    'route' => $route['route'],
                    'methods' => (string) $handler['methods'],
                    'permission' => $handler['permission_callback'],
                ];
            }
        }
    }

    protected function tearDown(): void
    {
        $GLOBALS['ccrm_test_caps'] = [];
    }

    public function testAccountSecurityIsOpenToEveryCrmUserOnly(): void
    {
        self::assertCount(7, self::$selfService); // two-step login (5) and connected apps (2)
        foreach (self::$selfService as $route) {
            $permission = $route['args']['permission_callback'];
            $GLOBALS['ccrm_test_caps'] = [Capabilities::ACCESS];
            self::assertTrue($permission(), $route['route']);
            foreach ([[], ['read', 'edit_posts']] as $caps) {
                $GLOBALS['ccrm_test_caps'] = $caps;
                self::assertFalse($permission(), $route['route']);
            }
        }
    }

    public function testRoutesAreRegistered(): void
    {
        self::assertGreaterThanOrEqual(20, count(self::$endpoints));
    }

    public function testEveryRouteHasAPermissionCallback(): void
    {
        foreach (self::$endpoints as $endpoint) {
            self::assertIsCallable($endpoint['permission'], $endpoint['route']);
            self::assertNotSame('__return_true', $endpoint['permission'], $endpoint['route']);
        }
    }

    public function testAnonymousAndPlainUsersAreRefusedEverywhere(): void
    {
        foreach ([[], [Capabilities::ACCESS], ['read', 'edit_posts']] as $caps) {
            $GLOBALS['ccrm_test_caps'] = $caps;
            foreach (self::$endpoints as $endpoint) {
                if ($caps === [Capabilities::ACCESS] && in_array($endpoint['route'], self::ACCESS_ONLY, true)) {
                    self::assertTrue(($endpoint['permission'])(), $endpoint['route']);
                    continue;
                }
                self::assertFalse(
                    ($endpoint['permission'])(),
                    sprintf('%s %s allowed with [%s]', $endpoint['methods'], $endpoint['route'], implode(', ', $caps))
                );
            }
        }
    }

    public function testCapabilitiesWithoutCrmAccessAreRefused(): void
    {
        $GLOBALS['ccrm_test_caps'] = array_values(array_diff(Capabilities::all(), [Capabilities::ACCESS]));
        foreach (self::$endpoints as $endpoint) {
            self::assertFalse(($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
        }
    }

    public function testOwnerIsAllowedEverywhere(): void
    {
        $GLOBALS['ccrm_test_caps'] = Capabilities::roles()['ccrm_owner'][1];
        foreach (self::$endpoints as $endpoint) {
            self::assertTrue(($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
        }
    }

    public function testReadOnlyRoleCanReadButNotWrite(): void
    {
        $GLOBALS['ccrm_test_caps'] = Capabilities::roles()['ccrm_readonly'][1];
        foreach (self::$endpoints as $endpoint) {
            // Settings are for the owner only, even to read; money needs finance access.
            $isRead = $endpoint['methods'] === 'GET' && !str_starts_with($endpoint['route'], '/settings') && !self::isFinance($endpoint['route']);
            self::assertSame($isRead, ($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
        }
    }

    public function testMembersCanWorkOnProjectsButNotEditClients(): void
    {
        $GLOBALS['ccrm_test_caps'] = Capabilities::roles()['ccrm_member'][1];
        foreach (self::$endpoints as $endpoint) {
            if ($endpoint['methods'] === 'GET' || $endpoint['methods'] === 'DELETE') {
                continue;
            }
            // WordPress build prompts are project work too.
            $isProjectWork = str_starts_with($endpoint['route'], '/projects') || str_starts_with($endpoint['route'], '/tasks')
                || str_starts_with($endpoint['route'], '/prompts') || str_ends_with($endpoint['route'], '/prompts');
            self::assertSame($isProjectWork, ($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
        }
    }

    public function testAccountantCanOnlyChangeFinance(): void
    {
        $GLOBALS['ccrm_test_caps'] = Capabilities::roles()['ccrm_accountant'][1];
        foreach (self::$endpoints as $endpoint) {
            if ($endpoint['methods'] !== 'GET') {
                self::assertSame(self::isFinance($endpoint['route']), ($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
            }
        }
    }

    public function testManagerCanReadButNotChangeMoney(): void
    {
        $GLOBALS['ccrm_test_caps'] = Capabilities::roles()['ccrm_manager'][1];
        foreach (self::$endpoints as $endpoint) {
            if (self::isFinance($endpoint['route'])) {
                self::assertSame($endpoint['methods'] === 'GET', ($endpoint['permission'])(), $endpoint['methods'] . ' ' . $endpoint['route']);
            }
        }
    }

    private static function isFinance(string $route): bool
    {
        // /settings/finance is owner-only, like every setting.
        return str_starts_with($route, '/finance') || (str_starts_with($route, '/clients/') && str_ends_with($route, '/finance'));
    }

    public function testOnlyRolesWithDeleteCanArchive(): void
    {
        foreach (Capabilities::roles() as $slug => [, $caps]) {
            $GLOBALS['ccrm_test_caps'] = $caps;
            $canDelete = in_array(Capabilities::CLIENTS_DELETE, $caps, true);
            foreach (self::$endpoints as $endpoint) {
                // Unlinking a contact, archiving a task and turning off a report's share link are
                // routine edits, not deletions of records.
                if ($endpoint['methods'] === 'DELETE' && !str_contains($endpoint['route'], '/contacts/(?P<contact_id>')
                    && !str_starts_with($endpoint['route'], '/tasks/') && !str_ends_with($endpoint['route'], '/share')) {
                    self::assertSame($canDelete, ($endpoint['permission'])(), $slug . ' DELETE ' . $endpoint['route']);
                }
            }
        }
    }
}
