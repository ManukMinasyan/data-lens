# Data Lens — Custom Reporting for Filament

[![Latest Version on Packagist](https://img.shields.io/packagist/v/padmission/data-lens.svg?style=flat-square)](https://packagist.org/packages/padmission/data-lens)
[![Total Downloads](https://img.shields.io/packagist/dt/padmission/data-lens.svg?style=flat-square)](https://packagist.org/packages/padmission/data-lens)
[![Tests](https://img.shields.io/github/actions/workflow/status/Padmission/data-lens/run-tests.yml?branch=4.x&label=tests&style=flat-square)](https://github.com/Padmission/data-lens/actions/workflows/run-tests.yml)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue.svg?style=flat-square)](LICENSE)

Data Lens is a reporting plugin for Laravel Filament panels. Administrators build dynamic custom reports — columns from any model or relationship, advanced filters, aggregate columns, calculated fields — and export to CSV/XLSX or schedule them by email.

## Requirements

- PHP 8.3+
- Laravel 12.x or 13.x
- Filament 5.12.1+

## Installation

```bash
composer require padmission/data-lens
php artisan data-lens:install
```

The interactive installer detects your Filament panel(s), publishes the config and migrations, runs the migrations, and registers the plugin.

## Documentation

Full documentation — configuration, multi-tenancy, database connections, calculated fields, the report API, scheduling, and exports — lives at **[padmission.github.io/data-lens](https://padmission.github.io/data-lens/)**.

## Database connections

Report queries and schema introspection use the reportable model's connection unless you set `DATA_LENS_DB_CONNECTION` or register `DataLens::resolveConnectionUsing()`. Data Lens's own tables (custom reports, schedules, summaries) stay on the application default connection.

```php
// config/data-lens.php
'db_connection' => env('DATA_LENS_DB_CONNECTION'),
```

```php
DataLens::resolveConnectionUsing(function (Model $model): ?string {
    return str_starts_with($model::class, 'App\\Models\\Analytics\\')
        ? 'analytics_warehouse'
        : null;
});
```

Resolution order: closure (non-empty string), then `db_connection`, then the model's own connection. See [Database connections](https://padmission.github.io/data-lens/essentials/database-connections).

## Contributing

See [CONTRIBUTING](.github/CONTRIBUTING.md). Contributions are welcome.

## Security

Please review [our security policy](.github/SECURITY.md) for how to report vulnerabilities. Do not open public issues for security reports.

## Credits

- [Padmission](https://github.com/Padmission)
- [All Contributors](https://github.com/Padmission/data-lens/contributors)

## License

The MIT License (MIT). See [LICENSE](LICENSE).
