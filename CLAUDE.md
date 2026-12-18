# Chick CRM – instructions for coding agents

WordPress plugin for Chick Service's internal CRM. It runs on a dedicated WordPress install (crm.chickservice.com) on shared Hostinger hosting.

- PHP 8.1+ (target 8.2), PSR-4 under `ChickCRM\` in `src/`. One namespace per module.
- Custom tables are prefixed `{$wpdb->prefix}ccrm_`. Ids are UUIDv7 stored as `BINARY(16)`.
- Schema changes are new files in `src/Database/Migrations/` (never edit a shipped migration).
- REST routes live under `chick-crm/v1`. Permission callbacks must check a capability from `Auth\Capabilities`.
- Writes go through a service that validates input and calls `Audit\AuditLog::record()`.
- Money: `Core\Money` (integer minor units; CAD and USD 2 decimals, XAF 0).
- Shared hosting: no long-running processes; background work goes through Action Scheduler in short steps.
- Never create fake sample data or simulated integrations.
- Run `composer test` and `composer analyse` before committing.
