<?php

declare(strict_types=1);

namespace ChickCRM\Auth;

/**
 * Creates or refreshes the CRM roles. Safe to run on every activation.
 */
final class Roles
{
    public static function install(): void
    {
        foreach (Capabilities::roles() as $slug => [$name, $caps]) {
            remove_role($slug);
            add_role($slug, $name, array_fill_keys(array_merge(['read'], $caps), true));
        }

        $admin = get_role('administrator');
        if ($admin !== null) {
            foreach (Capabilities::all() as $cap) {
                $admin->add_cap($cap);
            }
        }
    }
}
