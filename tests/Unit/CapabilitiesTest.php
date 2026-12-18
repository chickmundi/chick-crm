<?php

declare(strict_types=1);

namespace ChickCRM\Tests\Unit;

use ChickCRM\Auth\Capabilities;
use PHPUnit\Framework\TestCase;

final class CapabilitiesTest extends TestCase
{
    public function testEveryRoleCanAccessAndOnlyUsesKnownCapabilities(): void
    {
        foreach (Capabilities::roles() as $slug => [, $caps]) {
            self::assertContains(Capabilities::ACCESS, $caps, $slug);
            self::assertSame([], array_diff($caps, Capabilities::all()), $slug);
        }
    }

    public function testOnlyOwnerCanDeleteClientsOrManageSettings(): void
    {
        foreach (Capabilities::roles() as $slug => [, $caps]) {
            $isOwner = $slug === 'ccrm_owner';
            self::assertSame($isOwner, in_array(Capabilities::CLIENTS_DELETE, $caps, true), $slug);
            self::assertSame($isOwner, in_array(Capabilities::SETTINGS_MANAGE, $caps, true), $slug);
        }
    }

    public function testReadOnlyRoleCannotWrite(): void
    {
        $caps = Capabilities::roles()['ccrm_readonly'][1];
        foreach ($caps as $cap) {
            self::assertStringNotContainsString('write', $cap);
        }
    }

    public function testAccountantCannotTouchProjectsOrResearch(): void
    {
        $caps = Capabilities::roles()['ccrm_accountant'][1];
        self::assertNotContains(Capabilities::PROJECTS_WRITE, $caps);
        self::assertNotContains(Capabilities::RESEARCH_RUN, $caps);
    }
}
