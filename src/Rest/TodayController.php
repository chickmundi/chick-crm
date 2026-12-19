<?php

declare(strict_types=1);

namespace ChickCRM\Rest;

use ChickCRM\Auth\Capabilities;
use ChickCRM\Deals\DealRepository;
use ChickCRM\Projects\ProjectRepository;
use ChickCRM\Tasks\TaskRepository;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * /today: what needs the current user's attention, and /team: people who can be assigned work.
 */
final class TodayController
{
    use RestHelpers;

    public function registerRoutes(): void
    {
        register_rest_route(ClientsController::NAMESPACE, '/today', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'today'],
            'permission_callback' => self::can(Capabilities::ACCESS),
            'args' => ['date' => ['type' => 'string', 'default' => '']],
        ]);
        register_rest_route(ClientsController::NAMESPACE, '/team', [
            'methods' => WP_REST_Server::READABLE,
            'callback' => [$this, 'team'],
            'permission_callback' => self::can(Capabilities::ACCESS),
        ]);
    }

    /**
     * Sections are filled only for what the user may see. The browser sends its local date
     * so "today" matches David's day in Toronto, not the server's.
     */
    public function today(WP_REST_Request $request): WP_REST_Response
    {
        $date = (string) $request->get_param('date');
        $today = preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : gmdate('Y-m-d');
        $base = new \DateTimeImmutable($today, new \DateTimeZone('UTC'));
        $yesterday = $base->modify('-1 day')->format('Y-m-d');
        $week = $base->modify('+7 days')->format('Y-m-d');
        $fortnight = $base->modify('+14 days')->format('Y-m-d');
        $userId = get_current_user_id();
        $out = ['date' => $today, 'overdue' => [], 'today' => [], 'week' => [], 'undated' => [], 'deals_closing' => [], 'projects_due' => []];

        if (current_user_can(Capabilities::PROJECTS_READ)) {
            $tasks = new TaskRepository();
            $out['overdue'] = $tasks->search($userId, null, $yesterday, false, false, 100);
            $out['today'] = $tasks->search($userId, $today, $today, false, false, 100);
            $out['week'] = $tasks->search($userId, $base->modify('+1 day')->format('Y-m-d'), $week, false, false, 100);
            $out['undated'] = $tasks->search($userId, null, null, false, true, 50);
            $out['projects_due'] = (new ProjectRepository())->dueBy($fortnight, 20);
        }
        if (current_user_can(Capabilities::CLIENTS_READ)) {
            $out['deals_closing'] = (new DealRepository())->closingBy($fortnight, 20);
        }

        return new WP_REST_Response($out);
    }

    public function team(): WP_REST_Response
    {
        $users = get_users(['fields' => ['ID', 'display_name'], 'orderby' => 'display_name']);
        $team = [];
        foreach ($users as $user) {
            if (user_can((int) $user->ID, Capabilities::ACCESS)) {
                $team[] = ['id' => (int) $user->ID, 'name' => (string) $user->display_name];
            }
        }

        return new WP_REST_Response($team);
    }
}
