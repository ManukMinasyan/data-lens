<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Padmission\DataLens\DataLens;
use Padmission\DataLens\Services\ModelInfo\ModelFinder;

class SuggestExcludedColumnsCommand extends Command
{
    protected $signature = 'data-lens:suggest-excluded-columns
                            {--format=table : Output format (table, config, json)}
                            {--model=* : Specific models to analyze}
                            {--include-timestamps : Include timestamp columns in suggestions}';

    protected $description = 'Analyze your models and suggest columns that should be excluded from Data Lens reports for security reasons';

    protected array $sensitivePatterns = [
        'HIGH' => [
            // Authentication & Security
            'password', 'passwd', 'pwd', 'pass_', 'secret', 'private_key', 'encryption_key',
            'access_token', 'refresh_token', 'bearer_token', 'auth_token', 'session_token',
            'api_key', 'api_secret', 'client_secret', 'oauth_', 'jwt_', 'hash_salt',

            // Financial Data (PCI-DSS)
            'credit_card', 'card_number', 'cvv', 'cvc', 'card_security', 'pan_',
            'bank_account', 'account_number', 'routing_number', 'iban', 'swift_code',
            'sort_code', 'bsb_', 'ach_', 'wire_', 'payment_method',

            // Personal Identifiers (PII)
            'ssn', 'social_security', 'sin_', 'tax_id', 'national_id', 'passport',
            'driver_license', 'license_number', 'identification_', 'id_number',

            // Biometric & Medical Identifiers
            'fingerprint', 'biometric', 'dna_', 'blood_type', 'medical_record',
            'patient_id', 'mrn_', 'health_record', 'hipaa_',
        ],

        'MEDIUM' => [
            // Financial Information
            'salary', 'wage', 'income', 'compensation', 'bonus', 'commission',
            'cost_', 'price_', 'amount_', 'balance_', 'credit_limit', 'debt_',

            // Personal Information
            'phone', 'mobile', 'cell_', 'address', 'street_', 'zip_', 'postal_',
            'date_of_birth', 'dob', 'birth_date', 'age_', 'gender_', 'race_',
            'emergency_contact', 'next_of_kin', 'guardian_', 'spouse_',

            // Employment & HR
            'employee_id', 'badge_', 'department_', 'position_', 'title_',
            'hire_date', 'termination_', 'performance_', 'review_', 'disciplinary_',

            // Internal System Data
            'internal_', 'admin_', 'system_', 'debug_', 'test_', 'temp_',
            'legacy_', 'migration_', 'backup_', 'archive_', 'log_',

            // Medical Information
            'diagnosis', 'treatment_', 'medication_', 'prescription_', 'allergy_',
            'insurance_', 'provider_', 'physician_', 'clinic_', 'hospital_',
        ],

        'LOW' => [
            // Multi-tenancy & Organization
            'tenant_id', 'organization_id', 'company_id', 'client_id', 'workspace_',
            'domain_', 'subdomain_', 'realm_', 'namespace_',

            // Technical Metadata
            'hash', 'checksum_', 'signature_', 'digest_', 'fingerprint_',
            'verification_', 'validation_', 'confirmation_', 'activation_',
            'two_factor', '2fa_', 'mfa_', 'totp_', 'backup_codes',

            // Audit & Tracking
            'ip_address', 'user_agent', 'referrer_', 'utm_', 'tracking_',
            'session_', 'cookie_', 'browser_', 'device_', 'platform_',

            // Business Intelligence
            'analytics_', 'metrics_', 'stats_', 'kpi_', 'conversion_',
            'funnel_', 'cohort_', 'segment_', 'score_', 'rating_',

            // Configuration & Settings
            'config_', 'setting_', 'preference_', 'option_', 'flag_',
            'feature_', 'toggle_', 'switch_', 'mode_', 'state_',
        ],
    ];

    protected array $timestampColumns = ['created_at', 'updated_at', 'deleted_at', 'email_verified_at'];

    public function handle(): int
    {
        $this->info('🔍 Analyzing models for potentially sensitive columns...');
        $this->newLine();

        $models = $this->getModelsToAnalyze();
        if ($models === []) {
            $this->warn('No models found to analyze.');

            return self::FAILURE;
        }

        $this->line('Found ' . count($models) . ' models to analyze');
        $this->newLine();

        $suggestions = $this->analyzeModels($models);
        $this->outputResults($suggestions);

        return self::SUCCESS;
    }

    protected function getModelsToAnalyze(): array
    {
        $specifiedModels = $this->option('model');

        if (! empty($specifiedModels)) {
            return array_filter($specifiedModels, function ($modelClass): bool {
                if (! class_exists($modelClass)) {
                    $this->warn("⚠️  Model class '{$modelClass}' does not exist");

                    return false;
                }

                return true;
            });
        }

        $excludedModels = config('data-lens.excluded_models', []);

        return ModelFinder::all()
            ->filter(fn ($modelClass): bool => ! in_array($modelClass, $excludedModels))
            ->toArray();
    }

    protected function analyzeModels(array $models): array
    {
        $currentConfig = config('data-lens.excluded_columns', ['global' => [], 'models' => []]);
        $suggestions = ['global' => [], 'models' => [], 'stats' => ['total_models' => 0, 'sensitive_columns' => 0]];
        $globalColumnCounts = [];

        foreach ($models as $modelClass) {
            try {
                $modelInstance = app($modelClass);
                $tableName = $modelInstance->getTable();
                $schema = Schema::connection(DataLens::resolveConnectionFor($modelInstance));

                if (! $schema->hasTable($tableName)) {
                    $this->warn("⚠️  Table '{$tableName}' does not exist");

                    continue;
                }

                $columns = $schema->getColumnListing($tableName);
                $sensitiveColumns = $this->findSensitiveColumns($columns, $currentConfig, $modelClass);

                $suggestions['stats']['total_models']++;

                if ($sensitiveColumns !== []) {
                    $suggestions['models'][$modelClass] = $sensitiveColumns;
                    $suggestions['stats']['sensitive_columns'] += count($sensitiveColumns);

                    foreach ($sensitiveColumns as $column) {
                        $globalColumnCounts[$column['name']] = ($globalColumnCounts[$column['name']] ?? 0) + 1;
                    }
                }

            } catch (Exception $e) {
                $this->warn("⚠️  Could not analyze '{$modelClass}': {$e->getMessage()}");
            }
        }

        // Suggest global exclusions for columns appearing in 2+ models or 30% of models
        $threshold = max(2, (int) ($suggestions['stats']['total_models'] * 0.3));
        foreach ($globalColumnCounts as $columnName => $count) {
            if ($count >= $threshold) {
                $suggestions['global'][] = [
                    'name' => $columnName,
                    'appears_in' => $count,
                    'risk_level' => $this->getRiskLevel($columnName),
                ];
            }
        }

        return $suggestions;
    }

    protected function findSensitiveColumns(array $columns, array $currentConfig, string $modelClass): array
    {
        $alreadyExcluded = array_merge(
            $currentConfig['global'] ?? [],
            $currentConfig['models'][$modelClass] ?? []
        );

        $includeTimestamps = $this->option('include-timestamps');
        $sensitive = [];

        foreach ($columns as $column) {
            if (in_array($column, $alreadyExcluded)) {
                continue;
            }

            $riskLevel = $this->getRiskLevel($column);
            $isTimestamp = in_array($column, $this->timestampColumns);

            if ($riskLevel && ($includeTimestamps || ! $isTimestamp)) {
                $sensitive[] = [
                    'name' => $column,
                    'risk_level' => $riskLevel,
                ];
            }
        }

        return $sensitive;
    }

    protected function getRiskLevel(string $column): ?string
    {
        $lowerColumn = strtolower($column);

        // Skip common false positives
        if ($this->isFalsePositive($lowerColumn)) {
            return null;
        }

        foreach ($this->sensitivePatterns as $riskLevel => $patterns) {
            foreach ($patterns as $pattern) {
                if ($this->isPatternMatch($lowerColumn, $pattern)) {
                    return $riskLevel;
                }
            }
        }

        return null;
    }

    protected function isPatternMatch(string $column, string $pattern): bool
    {
        // Exact match for patterns ending with underscore (more specific)
        if (str_ends_with($pattern, '_')) {
            return str_starts_with($column, $pattern) || str_contains($column, '_' . $pattern);
        }

        // For other patterns, use contains but with word boundary awareness
        if (str_contains($column, $pattern)) {
            // Avoid false positives like 'key' matching 'primary_key' or 'monkey'
            if (in_array($pattern, ['key', 'hash', 'token', 'id'])) {
                return $this->isWordBoundaryMatch($column, $pattern);
            }

            return true;
        }

        return false;
    }

    protected function isWordBoundaryMatch(string $column, string $pattern): bool
    {
        // Check if pattern appears as a whole word (bounded by underscores, start, or end)
        $regex = '/(?:^|_)' . preg_quote($pattern, '/') . '(?:_|$)/';

        return preg_match($regex, $column) === 1;
    }

    protected function isFalsePositive(string $column): bool
    {
        $falsePositives = [
            // Common non-sensitive columns that might match patterns
            'primary_key', 'foreign_key', 'composite_key', 'public_key_id',
            'password_reset_at', 'password_changed_at', // timestamps, not actual passwords
            'api_version', 'api_endpoint', 'api_response', // API-related but not secrets
            'token_expires_at', 'token_created_at', // token timestamps
            'hash_algorithm', 'hash_type', // metadata about hashing, not actual hashes
            'address_line_1', 'address_line_2', 'address_type', // if just metadata
            'phone_type', 'phone_verified_at', // phone metadata
            'internal_notes_count', 'internal_stats', // counts/stats, not actual internal data
            'debug_enabled', 'debug_level', // debug settings, not debug data
            'test_mode', 'test_environment', // test settings
            'tenant_name', 'tenant_slug', // tenant identifiers that might be public
            'organization_name', 'organization_slug', // public org identifiers
            'verification_sent_at', 'verification_completed_at', // timestamps
            'two_factor_enabled', 'two_factor_backup_codes_generated_at', // settings/timestamps
        ];

        return in_array($column, $falsePositives);
    }

    protected function getColumnContext(string $column, string $riskLevel): string
    {
        return match ($riskLevel) {
            'HIGH' => 'Critical security data',
            'MEDIUM' => 'Sensitive personal/business data',
            'LOW' => 'Potentially sensitive data',
            default => 'Review for sensitivity',
        };
    }

    protected function outputResults(array $suggestions): void
    {
        match ($this->option('format')) {
            'config' => $this->outputAsConfig($suggestions),
            'json' => $this->outputAsJson($suggestions),
            default => $this->outputAsTable($suggestions),
        };

        if (! empty($suggestions['global']) || ! empty($suggestions['models'])) {
            $this->newLine();
            $this->info('💡 Review these suggestions and add them to your config/data-lens.php file');
            $this->comment('   Use --format=config to get copy-pastable configuration');
            $this->comment('   Use --include-timestamps to also see timestamp columns');
        }
    }

    protected function outputAsTable(array $suggestions): void
    {
        if (! empty($suggestions['global'])) {
            $this->info('🌍 Suggested Global Exclusions:');
            $this->table(
                ['Column', 'Risk', 'Appears In'],
                array_map(fn (array $item): array => [$item['name'], $this->colorizeRisk($item['risk_level']), $item['appears_in']], $suggestions['global'])
            );
            $this->newLine();
        }

        if (! empty($suggestions['models'])) {
            $this->info('🏠 Model-Specific Exclusions:');
            foreach ($suggestions['models'] as $modelClass => $columns) {
                $this->comment(class_basename($modelClass) . ':');
                $this->table(
                    ['Column', 'Risk'],
                    array_map(fn (array $col): array => [$col['name'], $this->colorizeRisk($col['risk_level'])], $columns)
                );
                $this->newLine();
            }
        }

        $stats = $suggestions['stats'];
        $this->info("📊 Found {$stats['sensitive_columns']} sensitive columns in {$stats['total_models']} models");

        if (empty($suggestions['global']) && empty($suggestions['models'])) {
            $this->newLine();
            $this->comment('✅ Great! No additional sensitive columns found.');
            $this->comment('   Your current exclusion configuration appears comprehensive.');
        }
    }

    protected function outputAsConfig(array $suggestions): void
    {
        $this->info('📝 Copy this to your config/data-lens.php excluded_columns section:');
        $this->newLine();

        $this->line("'excluded_columns' => [");
        $this->line("    'global' => [");
        foreach ($suggestions['global'] as $item) {
            $this->line("        '{$item['name']}', // {$item['risk_level']} risk");
        }
        $this->line('    ],');

        if (! empty($suggestions['models'])) {
            $this->newLine();
            $this->line("    'models' => [");
            foreach ($suggestions['models'] as $modelClass => $columns) {
                $this->line("        \\{$modelClass}::class => [");
                foreach ($columns as $column) {
                    $this->line("            '{$column['name']}', // {$column['risk_level']} risk");
                }
                $this->line('        ],');
            }
            $this->line('    ],');
        }

        $this->line('],');
    }

    protected function outputAsJson(array $suggestions): void
    {
        $this->line(json_encode($suggestions, JSON_PRETTY_PRINT));
    }

    protected function colorizeRisk(string $riskLevel): string
    {
        return match ($riskLevel) {
            'HIGH' => "<fg=red>{$riskLevel}</>",
            'MEDIUM' => "<fg=yellow>{$riskLevel}</>",
            'LOW' => "<fg=green>{$riskLevel}</>",
            default => $riskLevel,
        };
    }
}
