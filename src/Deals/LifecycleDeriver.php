<?php

declare(strict_types=1);

namespace ChickCRM\Deals;

/**
 * Works out a client's lifecycle stage from its deals, unless someone set the stage by hand.
 * Only the sales part of the lifecycle is derived here; once a client is onboarding or later,
 * projects (Phase 1, part 3) take over and deals no longer move the stage.
 */
final class LifecycleDeriver
{
    /** Lifecycle stages that come after the sale. Deals never move a client back from these. */
    public const POST_SALE = ['onboarding', 'active_project', 'awaiting_client', 'completed', 'maintenance'];

    /** Deal stage key => client lifecycle stage, in order of progress. */
    public const OPEN_STAGE_MAP = [
        'lead' => 'new_lead',
        'qualified' => 'contacted',
        'discovery' => 'discovery',
        'proposal_sent' => 'proposal_sent',
        'negotiation' => 'negotiation',
    ];

    /**
     * @param list<array{key: string, kind: string}> $deals The client's active deals: stage key and kind (open, won, lost).
     * @return string|null The derived stage, or null to leave the current stage alone.
     */
    public static function derive(string $currentStage, array $deals): ?string
    {
        if (in_array($currentStage, self::POST_SALE, true) || $deals === []) {
            return null;
        }
        foreach ($deals as $deal) {
            if ($deal['kind'] === 'won') {
                return 'won';
            }
        }
        $best = null;
        $bestRank = -1;
        $order = array_keys(self::OPEN_STAGE_MAP);
        foreach ($deals as $deal) {
            if ($deal['kind'] !== 'open') {
                continue;
            }
            $rank = array_search($deal['key'], $order, true);
            // A custom stage David added counts as early in the pipeline.
            $rank = $rank === false ? 0 : $rank;
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $best = self::OPEN_STAGE_MAP[$order[$rank]];
            }
        }
        if ($best !== null) {
            return $best;
        }

        // Every deal is lost.
        return 'lost_archived';
    }
}
