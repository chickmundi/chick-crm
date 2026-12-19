<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Projects\DefaultTemplates;
use ChickCRM\Projects\ProgressCalculator;
use ChickCRM\Projects\ProjectValidator;
use ChickCRM\Tasks\TaskValidator;
use PHPUnit\Framework\TestCase;

final class ProjectRulesTest extends TestCase
{
    private const CLIENT = '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b';

    public function testProgressRoundsDownAndHandlesEmptyProjects(): void
    {
        self::assertSame(0, ProgressCalculator::percent(0, 0));
        self::assertSame(66, ProgressCalculator::percent(2, 3));
        self::assertSame(99, ProgressCalculator::percent(199, 200));
        self::assertSame(100, ProgressCalculator::percent(3, 3));
    }

    public function testCurrentStageIsTheEarliestWithOpenTasks(): void
    {
        $stages = ['discovery', 'design', 'launch'];
        self::assertSame('design', ProgressCalculator::currentStage($stages, ['launch', 'design']));
        self::assertSame('launch', ProgressCalculator::currentStage($stages, []));
        self::assertNull(ProgressCalculator::currentStage([], ['design']));
    }

    public function testClientStageFromProjects(): void
    {
        self::assertSame('active_project', ProgressCalculator::clientStage('won', ['active']));
        self::assertSame('active_project', ProgressCalculator::clientStage('completed', ['completed', 'on_hold']));
        self::assertSame('completed', ProgressCalculator::clientStage('active_project', ['completed', 'cancelled']));
        self::assertNull(ProgressCalculator::clientStage('active_project', ['cancelled']));
        self::assertNull(ProgressCalculator::clientStage('maintenance', ['active']));
        self::assertNull(ProgressCalculator::clientStage('awaiting_client', ['active']));
        self::assertNull(ProgressCalculator::clientStage('won', []));
    }

    public function testTemplatesAreConsistent(): void
    {
        $types = DefaultTemplates::all();
        self::assertCount(4, $types);
        self::assertSame(count($types), count(array_unique(array_column($types, 'key'))));
        foreach ($types as $type) {
            $stageKeys = array_column($type['template']['stages'], 'key');
            self::assertNotEmpty($type['template']['tasks'], $type['key']);
            $order = array_flip($stageKeys);
            $previous = -1;
            foreach ($type['template']['tasks'] as $task) {
                self::assertContains($task['stage'], $stageKeys, $type['key'] . ': ' . $task['title']);
                self::assertGreaterThanOrEqual(0, $task['offset_days']);
                self::assertLessThanOrEqual(255, mb_strlen($task['title']));
                self::assertGreaterThanOrEqual($previous, $order[$task['stage']], $type['key'] . ' tasks follow the workflow order');
                $previous = $order[$task['stage']];
            }
        }
    }

    public function testProjectValidation(): void
    {
        $v = new ProjectValidator();
        $missing = $v->validate([], true)['errors'];
        self::assertArrayHasKey('name', $missing);
        self::assertArrayHasKey('client_id', $missing);

        $dates = $v->validate(['name' => 'Site', 'client_id' => self::CLIENT, 'start_date' => '2027-02-01', 'due_date' => '2027-01-15'], true);
        self::assertArrayHasKey('due_date', $dates['errors']);

        $budget = $v->validate(['name' => 'Site', 'client_id' => self::CLIENT, 'budget' => '3,200.00', 'currency' => 'CAD'], true);
        self::assertSame([], $budget['errors']);
        self::assertSame(320000, $budget['data']['budget_minor']);

        self::assertArrayHasKey('status', $v->validate(['status' => 'paused'], false)['errors']);
    }

    public function testTaskValidation(): void
    {
        $v = new TaskValidator();
        $missing = $v->validate(['status' => 'todo'], true)['errors'];
        self::assertArrayHasKey('title', $missing);
        self::assertArrayHasKey('project_id', $missing);

        $ok = $v->validate(['title' => 'Homepage design', 'project_id' => self::CLIENT, 'status' => 'in_progress', 'due_date' => '2027-01-10', 'estimate_min' => '90'], true);
        self::assertSame([], $ok['errors']);
        self::assertSame(90, $ok['data']['estimate_min']);

        $bad = $v->validate(['status' => 'blocked', 'priority' => 'asap', 'due_date' => 'tomorrow'], false)['errors'];
        self::assertArrayHasKey('status', $bad);
        self::assertArrayHasKey('priority', $bad);
        self::assertArrayHasKey('due_date', $bad);
    }
}
