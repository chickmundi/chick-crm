<?php

declare(strict_types=1);

namespace ChickCRM\Projects;

/**
 * Pure rules for project progress and the client stage that projects imply.
 */
final class ProgressCalculator
{
    /** Rounded down, so a project only shows 100% when every task is done. */
    public static function percent(int $done, int $total): int
    {
        if ($total <= 0) {
            return 0;
        }

        return (int) floor(min($done, $total) * 100 / $total);
    }

    /**
     * The earliest workflow stage that still has open tasks; the last stage when none are open.
     *
     * @param list<string> $stageKeys In workflow order.
     * @param list<string> $openTaskStages Stage key of every open task.
     */
    public static function currentStage(array $stageKeys, array $openTaskStages): ?string
    {
        foreach ($stageKeys as $key) {
            if (in_array($key, $openTaskStages, true)) {
                return $key;
            }
        }

        return $stageKeys === [] ? null : $stageKeys[count($stageKeys) - 1];
    }

    /**
     * Client lifecycle stage implied by its projects, or null to leave it alone.
     * Any active or on-hold project means "active project"; when every project is completed
     * (and at least one exists), "completed". Clients on a maintenance plan stay there.
     *
     * @param list<string> $projectStatuses
     */
    public static function clientStage(string $current, array $projectStatuses): ?string
    {
        if ($projectStatuses === [] || $current === 'maintenance') {
            return null;
        }
        foreach ($projectStatuses as $status) {
            if ($status === 'active' || $status === 'on_hold') {
                return $current === 'awaiting_client' ? null : 'active_project';
            }
        }
        if (in_array('completed', $projectStatuses, true)) {
            return 'completed';
        }

        return null;
    }
}
