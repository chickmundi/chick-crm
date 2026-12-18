<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Deals\LifecycleDeriver;
use PHPUnit\Framework\TestCase;

final class LifecycleDeriverTest extends TestCase
{
    public function testNoDealsLeavesTheStageAlone(): void
    {
        self::assertNull(LifecycleDeriver::derive('contacted', []));
    }

    public function testMostAdvancedOpenDealWins(): void
    {
        $stage = LifecycleDeriver::derive('new_lead', [
            ['key' => 'discovery', 'kind' => 'open'],
            ['key' => 'proposal_sent', 'kind' => 'open'],
            ['key' => 'lost', 'kind' => 'lost'],
        ]);
        self::assertSame('proposal_sent', $stage);
    }

    public function testAnyWonDealMeansWon(): void
    {
        self::assertSame('won', LifecycleDeriver::derive('negotiation', [
            ['key' => 'negotiation', 'kind' => 'open'],
            ['key' => 'won', 'kind' => 'won'],
        ]));
    }

    public function testAllLostMeansLost(): void
    {
        self::assertSame('lost_archived', LifecycleDeriver::derive('proposal_sent', [['key' => 'lost', 'kind' => 'lost']]));
    }

    public function testCustomStagesCountAsEarly(): void
    {
        self::assertSame('new_lead', LifecycleDeriver::derive('new_lead', [['key' => 'referral_call', 'kind' => 'open']]));
    }

    public function testPostSaleStagesAreNeverMovedBack(): void
    {
        foreach (LifecycleDeriver::POST_SALE as $stage) {
            self::assertNull(LifecycleDeriver::derive($stage, [['key' => 'lead', 'kind' => 'open']]));
        }
    }
}
