<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Padmission\DataLens\Http\Middleware\DataLensApiAuth;
use Padmission\DataLens\Mail\ReportEmail;
use Padmission\DataLens\Notifications\ReportSharedNotification;
use Padmission\DataLens\Notifications\ReportSharedWithTenantNotification;

return [
    /*
    |==========================================================================
    | Core Settings
    |==========================================================================
    */

    'user_model' => User::class,

    // Dedicated disk for report exports and scheduled report files.
    // Prefer a private disk (e.g., 'local' or a private S3 bucket) — avoid public
    // disks so exported reports are only served through signed download URLs.
    'storage_disk' => env('DATA_LENS_STORAGE_DISK', env('FILAMENT_FILESYSTEM_DISK', 'local')),

    /*
    |==========================================================================
    | Multi-Tenancy
    |==========================================================================
    |
    | Enable this to automatically scope all reports to tenants.
    */

    'tenant_aware' => false,

    'tenant_context' => [
        'key' => 'tenant_id',
        // Callable returning true where a context with no tenant may report across
        // tenants (an admin panel). Use [Class::class, 'method'] so config:cache works.
        'allow_without_tenant' => null,
    ],

    /*
    |==========================================================================
    | Database Connection
    |==========================================================================
    |
    | Override the connection used for reportable model queries (data + schema
    | introspection). Useful for routing reports at a read replica configured
    | as a dedicated Laravel connection. Leave null to use each model's own
    | connection. This does NOT affect data-lens internal tables (custom
    | reports, schedules, etc.) — those always use their model's connection.
    */

    'db_connection' => env('DATA_LENS_DB_CONNECTION'),

    /*
    |==========================================================================
    | Model & Data Access Control
    |==========================================================================
    |
    | Control which models, relationships, and columns are accessible in reports.
    |
    | HOW IT WORKS:
    | 1. If 'included_*' is specified, ONLY those items are available
    | 2. Then 'excluded_*' is applied → removes items from the list
    | 3. Empty 'included_*' arrays → all items are available (default)
    |
    | TIP: Use inclusion for better security (explicit allowlist approach)
    */

    'included_models' => [
        // App\Models\User::class,
    ],

    'excluded_models' => [
        // App\Models\AdminUser::class,
    ],

    'included_relationships' => [
        // 'user',
    ],

    // Relationships to hide from reports
    'excluded_relationships' => [
        // 'adminNotes',
    ],

    /*
    |==========================================================================
    | Column Visibility Control
    |==========================================================================
    |
    | Control which database columns are visible in reports.
    */

    'included_columns' => [
        'global' => [
            // 'id',
            // 'name',
        ],

        'models' => [
            // App\Models\User::class => ['id', 'name', 'email'],
        ],
    ],

    'excluded_columns' => [
        'global' => [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'api_token',
            'api_key',
            'access_token',
            'refresh_token',
            'private_key',
        ],

        'models' => [
            // App\Models\User::class => ['social_security_number'],
        ],
    ],

    /*
    |==========================================================================
    | Feature Toggles
    |==========================================================================
    |
    | Control which features are available in your reports.
    */
    'features' => [
        'aggregation' => [
            'columns_enabled' => true,

            // Enable/disable aggregate filters
            'filters_enabled' => true,
        ],

        'sharing' => [
            // Enable/disable user-level sharing entirely
            'user_sharing_enabled' => true,

            // Enable/disable tenant-level sharing entirely
            'tenant_sharing_enabled' => false,

            // Automatically share new reports with the current tenant
            'auto_share_with_tenant' => false,

            'user_selection' => [
                // Class to filter users (implements UserFilterContract)
                'filter_query' => null,

                // Class to format user display (implements UserDisplayFormatterContract)
                'display_formatter' => null,

                // Columns to search when typing in the dropdown
                'searchable_columns' => ['name', 'email'],

                // Skip auto tenant scoping (set true when users relate via pivot table)
                'skip_auto_tenant_scope' => false,
            ],

            // Notification configuration when reports are shared
            'notifications' => [
                // Enable database notifications
                'database' => true,

                // Enable email notifications
                'email' => true,

                /**
                 * Notification class to use (must extend ReportSharedNotification)
                 * Override this to customize notification content and delivery
                 */
                'notification_class' => ReportSharedNotification::class,

                // Enable database notifications for tenant sharing
                'tenant_database' => true,

                // Enable email notifications for tenant sharing
                'tenant_email' => false,

                /**
                 * Notification class for tenant sharing (must extend ReportSharedWithTenantNotification)
                 */
                'tenant_notification_class' => ReportSharedWithTenantNotification::class,
            ],
        ],

        // Report filter builder.
        // 'style' => 'outline' shows conditions as sentences with an editor
        // beside them; 'classic' keeps the filter-group repeater and modals.
        // Both read and write the same saved filters.
        'filter_builder' => [
            'style' => 'outline',

            // Show a "Count matches" button that runs a COUNT query with the
            // unsaved filters when clicked.
            'count_matches' => true,
        ],

        // Control visibility of the report info section on view pages
        'report_info_section_visible' => false,

        // Allow report columns to opt into raw HTML rendering via format.html.
        // Set to false if untrusted users can create reports or populate cell data.
        'allow_html_column_format' => true,
    ],

    /*
    |==========================================================================
    | Export Settings
    |==========================================================================
    */

    'exports' => [
        'enabled' => true,
        'formats' => ['csv', 'xlsx'],
        'default_format' => 'csv',
        'chunk_size' => 2000,
        'should_queue' => true,
        'queue' => env('DATA_LENS_QUEUE'),
        'queue_connection' => env('DATA_LENS_QUEUE_CONNECTION'),

        // Rows per id-range chunk when partitioning a report for batched export.
        'chunk_rows' => 25000,

        // Excel's per-sheet row ceiling is 1,048,575; requests above this are refused.
        'xlsx_max_rows' => 250000,

        // How long completed/failed exports are kept before pruning deletes the record and its files.
        'prune_after_days' => 30,

        // An active export with no progress for this long is marked failed and stops blocking new exports.
        'stale_after_minutes' => 360,
    ],

    /*
    |==========================================================================
    | Report Scheduling (Email Distribution)
    |==========================================================================
    */

    'scheduling' => [
        'enabled' => false,
        'from_email' => env('MAIL_FROM_ADDRESS'),
        'from_name' => env('MAIL_FROM_NAME'),
        'queue' => env('DATA_LENS_QUEUE'),

        'max_attachment_size' => 1024, // KB
        'download_link_expiry_days' => 7,
        'max_recipients_per_schedule' => 50,
        'history_retention_days' => 30,

        // Optional allowlist of email domains permitted for scheduled report recipients
        // and manual "Run Now" test sends (e.g. ['company.com', 'subsidiary.com']).
        // Leave empty to permit any valid email domain.
        'allowed_recipient_domains' => [],
    ],

    /*
    |==========================================================================
    | Performance & Caching
    |==========================================================================
    */

    'cache' => [
        'enabled' => true,
        'force_in_local' => false,
        'prefix' => 'data_lens',

        // Cache summary results. Schema and metadata caching are unaffected.
        'summary_data_enabled' => true,

        // Cached summary results are keyed by the query each viewer runs, with
        // your global scopes applied, so viewers who see the same rows share one
        // result and viewers a scope narrows differently get their own. Set this
        // to true only if you narrow rows per user in PHP after the query runs,
        // which the query cannot show: each viewer then gets their own result.
        'summary_per_user' => false,

        'ttl' => [
            'model_fields' => 21600,            // 6 hours
            'model_relationships' => 21600,     // 6 hours
            'relationship_type' => 21600,       // 6 hours
            'summary_data' => 7200,             // 2 hours - more frequent refresh for dynamic data
            'report_data' => 3600,              // 1 hour - even more frequent for report results
        ],

        // Performance optimization settings
        'lazy_collection_threshold' => 10000,   // Use lazy collections above this record count
        'chunk_size' => 1000,                   // Chunk size for large dataset processing
        'summary_max_groups' => 50000,          // Maximum distinct groups retained in memory during summary aggregation (0 = no cap)
    ],

    /*
    |==========================================================================
    | Enterprise Per-Panel Routes (Optional)
    |==========================================================================
    |
    | Default configuration for per-panel API routes. These settings are used
    | when no plugin-specific configuration is provided. For enterprise deployments,
    | configure per-panel routes directly on the DataLensPlugin instance.
    */

    'api' => [
        'enabled' => env('DATA_LENS_API_ENABLED', true),
        'path' => env('DATA_LENS_API_PATH', 'api/data-lens/reports'),
        'middleware' => [
            DataLensApiAuth::class,
        ],
        'hide_auth_ui' => env('DATA_LENS_HIDE_AUTH_UI', false),
        // Accept the deprecated ?api_key= query parameter. Set to false to
        // require the X-API-Key header, keeping keys out of URL logs.
        'allow_query_string_api_key' => env('DATA_LENS_API_ALLOW_QUERY_STRING_KEY', true),
        'ip_whitelist' => [
            // '123.456.789.000',
        ],
        // Maximum API requests per minute per IP + report UUID (set to 0 to disable)
        'rate_limit_per_minute' => env('DATA_LENS_API_RATE_LIMIT', 120),
    ],

    /*
    |==========================================================================
    | Report Builder API
    |==========================================================================
    |
    | sample_rows: rows ReportInspector::describe() returns, at most 5.
    | summary_test_rows: rows each new or changed summary runs on during validation.
    */

    'builder' => [
        'sample_rows' => 5,
        'summary_test_rows' => 100,
    ],

    /*
    |==========================================================================
    | Advanced Settings
    |==========================================================================
    |
    | These settings rarely need to be changed.
    */

    'eligible_relationships' => [
        BelongsTo::class,
        HasOne::class,
        HasOneThrough::class,
        MorphOne::class,
        MorphTo::class,
        HasMany::class,
        HasManyThrough::class,
        BelongsToMany::class,
    ],

    // A custom relation class (one that extends HasMany, say) is treated as the
    // Eloquent relation type it is mapped to here, when it extends that type;
    // unmapped subclasses stay hidden.
    'relationship_type_aliases' => [
        // App\Models\Relations\ActiveUsers::class => HasMany::class,
    ],

    'columns' => [
        // Counts every path segment including the base relationship. Only
        // limits the picker UI; the query engine traverses deeper saved paths.
        'max_relationship_depth' => 3,
    ],

    'column_type_detection' => [
        'money_field_patterns' => [
            'price', 'cost', 'amount', 'total', 'subtotal', 'fee',
            'charge', 'payment', 'salary', 'wage', 'revenue',
            'profit', 'expense', 'balance', 'deposit', 'refund',
        ],
        'boolean_field_patterns' => [
            'is_', 'has_', 'can_', 'should_', 'active', 'enabled',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Migrations
    |--------------------------------------------------------------------------
    |
    | When a Data Lens upgrade adds migrations, they are copied into
    | database/migrations automatically after `composer install` or
    | `composer update` (package:discover) and before `php artisan migrate`,
    | so upgrading only needs your usual migrate step. Only apps that already
    | have Data Lens migrations published are affected. Set to false to
    | publish them yourself with `php artisan data-lens:upgrade`.
    |
    */
    'migrations' => [
        'auto_publish' => env('DATA_LENS_AUTO_PUBLISH_MIGRATIONS', true),
    ],

    'table_names' => [
        'custom_reports' => 'custom_reports',
        'custom_report_user' => 'custom_report_user',
        'custom_report_schedules' => 'custom_report_schedules',
        'custom_report_schedule_history' => 'custom_report_schedule_history',
        'custom_report_schedule_recipients' => 'custom_report_schedule_recipients',
        'custom_report_summaries' => 'custom_report_summaries',
        'data_lens_exports' => 'data_lens_exports',
        'custom_report_revisions' => 'custom_report_revisions',
    ],

    'column_names' => [
        'tenant_foreign_key' => 'tenant_id',
    ],

    'filename_templates' => [
        'exports' => 'report_{report_name}_{date}',
        'scheduling' => 'scheduled_{report_name}_{date}',
    ],

    'timezone' => [
        'default' => env('DATA_LENS_TIMEZONE', 'UTC'),
    ],

    /*
    |==========================================================================
    | Date & Time Formatting
    |==========================================================================
    |
    | Configure default date and time formats for tables and reports.
    */

    'date_formatting' => [
        'default_date_format' => 'Y-m-d',
        'default_datetime_format' => 'Y-m-d H:i:s',
        'default_time_format' => 'H:i:s',
        'use_locale_formatting' => false,
        'locale' => env('APP_LOCALE', 'en'),
    ],

    /*
    |==========================================================================
    | Currency Settings
    |==========================================================================
    |
    | Configure default currency for money columns.
    */

    'currency' => [
        'default' => env('DATA_LENS_DEFAULT_CURRENCY', 'USD'),
    ],

    'integrations' => [
        'custom_fields' => false,
        'advanced_tables' => false,
    ],

    'through_relationships' => [
        'max_depth' => 3,
        'optimize_queries' => true,
        'cache_ttl' => 43200, // 12 hours
    ],

    'mailable_classes' => [
        'report_email' => ReportEmail::class,
    ],
];
