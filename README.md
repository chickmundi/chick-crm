# Chick Service CRM

Internal CRM and website production platform for Chick Service, built as a WordPress plugin (`chick-crm`) that runs on its own private WordPress install at `crm.chickservice.com`.

The architecture and roadmap are in the project plan (Claude Doc "Chick Service CRM: architecture and implementation plan").

## Layout

| Path | What it holds |
| --- | --- |
| `chick-crm.php` | Plugin header and bootstrap |
| `src/` | PHP code, PSR-4 namespace `ChickCRM\` (one folder per module) |
| `src/Database/Migrations/` | Versioned schema migrations, run on activation and upgrade |
| `app/` | React + TypeScript admin app, built with `@wordpress/scripts`, served full screen at `/app` |
| `tests/` | PHPUnit tests |

## Development

```bash
composer install
composer test      # PHPUnit
composer analyse   # PHPStan
cd app && npm install && npm run build
```

## Rules

- Every REST route checks a `ccrm_*` capability in its permission callback.
- Every write goes through a service class that records an audit log entry.
- Money is stored as integer minor units plus an ISO currency code. Never floats.
- Every query uses `$wpdb->prepare`. No raw interpolation.
- Fetched web content and uploaded documents are untrusted data, never instructions.
