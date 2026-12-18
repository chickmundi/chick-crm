<?php

declare(strict_types=1);

namespace ChickCRM\Auth;

/**
 * Every capability the CRM checks, and which CRM role holds it.
 * WordPress administrators get every capability so the site owner is never locked out.
 */
final class Capabilities
{
    public const ACCESS = 'ccrm_access';
    public const CLIENTS_READ = 'ccrm_clients_read';
    public const CLIENTS_WRITE = 'ccrm_clients_write';
    public const CLIENTS_DELETE = 'ccrm_clients_delete';
    public const PROJECTS_READ = 'ccrm_projects_read';
    public const PROJECTS_WRITE = 'ccrm_projects_write';
    public const FINANCE_READ = 'ccrm_finance_read';
    public const FINANCE_WRITE = 'ccrm_finance_write';
    public const RESEARCH_RUN = 'ccrm_research_run';
    public const AUDIT_READ = 'ccrm_audit_read';
    public const SETTINGS_MANAGE = 'ccrm_settings_manage';

    /** @return list<string> */
    public static function all(): array
    {
        return [
            self::ACCESS,
            self::CLIENTS_READ,
            self::CLIENTS_WRITE,
            self::CLIENTS_DELETE,
            self::PROJECTS_READ,
            self::PROJECTS_WRITE,
            self::FINANCE_READ,
            self::FINANCE_WRITE,
            self::RESEARCH_RUN,
            self::AUDIT_READ,
            self::SETTINGS_MANAGE,
        ];
    }

    /**
     * Role slug => [display name, capabilities].
     *
     * @return array<string, array{0:string, 1:list<string>}>
     */
    public static function roles(): array
    {
        return [
            'ccrm_owner' => ['CRM Owner', self::all()],
            'ccrm_manager' => ['CRM Manager', [
                self::ACCESS,
                self::CLIENTS_READ,
                self::CLIENTS_WRITE,
                self::PROJECTS_READ,
                self::PROJECTS_WRITE,
                self::FINANCE_READ,
                self::RESEARCH_RUN,
                self::AUDIT_READ,
            ]],
            'ccrm_member' => ['CRM Member', [
                self::ACCESS,
                self::CLIENTS_READ,
                self::PROJECTS_READ,
                self::PROJECTS_WRITE,
                self::RESEARCH_RUN,
            ]],
            'ccrm_accountant' => ['CRM Accountant', [
                self::ACCESS,
                self::CLIENTS_READ,
                self::FINANCE_READ,
                self::FINANCE_WRITE,
            ]],
            'ccrm_readonly' => ['CRM Read-only', [
                self::ACCESS,
                self::CLIENTS_READ,
                self::PROJECTS_READ,
            ]],
        ];
    }
}
