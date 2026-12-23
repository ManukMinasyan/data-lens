<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Carbon\CarbonInterface;
use Carbon\Month;
use Carbon\WeekDay;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Padmission\DataLens\Data\RRuleConfigData;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Facades\Timezone;
use Padmission\DataLens\Models\CustomReportSchedule;
use RRule\RRule;
use Throwable;

class RRuleService
{
    private const int MAX_INTERVAL = 1000;

    private const int MAX_COUNT = 10000;

    private const int MIN_ALLOWED_YEAR = 1970;

    public function buildRRule(RRuleConfigData $config): string
    {
        $this->validateConfig($config);

        // Let the RRule library generate the compliant string
        return (new RRule($this->buildRuleOptions($config)))->rfcString();
    }

    public function buildScheduleRRule(RRuleConfigData $config, string $startDate, ?string $endDate, string $time, string $timezone): string
    {
        // Build from the calendar dates in the schedule's timezone. Converting a stored midnight instead
        // would move the dates back a day for zones west of the timezone it was stored in.
        [$hour, $minute] = array_map(intval(...), explode(':', $time));
        $config->startDate = now()->parse($startDate, $timezone)->setTime($hour, $minute, 0);

        if ($endDate !== null) {
            $until = now()->parse($endDate, $timezone)->endOfDay();

            if ($until->greaterThan($config->startDate)) {
                $config->endDate = $until;
            }
        }

        $this->validateConfig($config);
        $ruleOptions = $this->buildRuleOptions($config);

        // Later occurrences inherit DTSTART's time, so pin the set time or a DST gap's shift repeats every day.
        if ($config->startDate->format('H:i') !== sprintf('%02d:%02d', $hour, $minute)) {
            $ruleOptions = [...$ruleOptions, 'BYHOUR' => $hour, 'BYMINUTE' => $minute, 'BYSECOND' => 0];
        }

        return (new RRule($ruleOptions))->rfcString();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRuleOptions(RRuleConfigData $config): array
    {
        $ruleOptions = [];

        if ($config->startDate instanceof CarbonInterface) {
            $ruleOptions['DTSTART'] = $config->startDate->toDateTime();
        }

        if ($config->endDate instanceof CarbonInterface) {
            $ruleOptions['UNTIL'] = $config->endDate->toDateTime();
        }

        return [...$ruleOptions, ...$this->buildRRuleParams($config)];
    }

    private function buildRRuleParams(RRuleConfigData $config): array
    {
        $params = ['FREQ' => $config->frequency->value];

        if ($config->interval && $config->interval > 1) {
            $params['INTERVAL'] = $config->interval;
        }

        if ($config->count && $config->count > 0) {
            $params['COUNT'] = $config->count;
        }

        switch ($config->frequency) {
            case RecurrenceFrequency::WEEKLY:
                if ($config->byDay !== null && $config->byDay !== []) {
                    $params['BYDAY'] = implode(',', $config->byDay);
                }

                break;

            case RecurrenceFrequency::MONTHLY:
                if ($config->byDay !== null && $config->byDay !== []) {
                    $params['BYDAY'] = implode(',', $config->byDay);
                }

                // For monthly by date (1st, 15th of month, etc.)
                if ($config->byMonthDay !== null && $config->byMonthDay !== []) {
                    $params['BYMONTHDAY'] = implode(',', $config->byMonthDay);
                }

                // For set positions (1st, 2nd, last, etc.)
                if ($config->bySetPos !== null && $config->bySetPos !== []) {
                    $params['BYSETPOS'] = implode(',', $config->bySetPos);
                }

                break;

            case RecurrenceFrequency::YEARLY:
                if ($config->byMonth !== null && $config->byMonth !== []) {
                    $params['BYMONTH'] = implode(',', $config->byMonth);
                }
                if ($config->byMonthDay !== null && $config->byMonthDay !== []) {
                    $params['BYMONTHDAY'] = implode(',', $config->byMonthDay);
                }

                break;
        }

        return $params;
    }

    /**
     * Parse an RRULE string into config data
     *
     * @param  string  $rrule  The RRULE string
     * @return RRuleConfigData The parsed configuration
     *
     * @throws InvalidArgumentException If parsing fails
     */
    public function parseRRule(string $rrule): RRuleConfigData
    {
        return $this->parse($rrule, keepStartDate: true);
    }

    /**
     * Read a rule's recurrence pattern without its DTSTART, so a rule whose start date is out of range
     * can still be shown for editing. Never compute runs from the result.
     *
     * @throws InvalidArgumentException If parsing fails
     */
    public function parseRecurrencePattern(string $rrule): RRuleConfigData
    {
        return $this->parse($rrule, keepStartDate: false);
    }

    private function parse(string $rrule, bool $keepStartDate): RRuleConfigData
    {
        if ($rrule === '' || $rrule === '0') {
            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.empty_rrule'));
        }

        try {
            // Use the RRule library to parse the string
            $ruleObj = new RRule($rrule);
            $ruleArray = $ruleObj->getRule();

            // Extract and strictly allowlist frequency (rejects SECONDLY/MINUTELY/HOURLY)
            $rawFrequency = (string) ($ruleArray['FREQ'] ?? RecurrenceFrequency::DAILY->value);
            $frequency = RecurrenceFrequency::tryFrom($rawFrequency);
            if (! $frequency instanceof RecurrenceFrequency) {
                throw new InvalidArgumentException("Unsupported recurrence frequency: {$rawFrequency}");
            }

            $interval = isset($ruleArray['INTERVAL']) ? (int) $ruleArray['INTERVAL'] : 1;
            $count = isset($ruleArray['COUNT']) ? (int) $ruleArray['COUNT'] : null;

            // Create config object with basic properties
            $config = new RRuleConfigData(
                frequency: $frequency,
                interval: $interval,
                count: $count,
            );

            // Handle date objects
            $this->parseDateObjects($config, $ruleArray);
            if (! $keepStartDate) {
                $config->startDate = null;
            }

            $this->validateConfig($config);

            // Parse frequency-specific parameters
            $this->parseFrequencySpecificParams($config, $ruleArray, $frequency);

            return $config;
        } catch (Throwable $e) {
            Log::error('Failed to parse RRULE', [
                'rrule' => $rrule,
                'error' => $e->getMessage(),
            ]);

            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.failed_to_parse_rrule', ['message' => $e->getMessage()]), $e->getCode(), previous: $e);
        }
    }

    /**
     * Parse date objects from RRule array
     *
     * @param  RRuleConfigData  $config  The configuration to update
     * @param  array<string, mixed>  $ruleArray  The rule array
     */
    private function parseDateObjects(RRuleConfigData $config, array $ruleArray): void
    {
        // Handle DTSTART as DateTime object
        if (isset($ruleArray['DTSTART']) && $ruleArray['DTSTART'] instanceof DateTimeInterface) {
            $config->startDate = now()->parse($ruleArray['DTSTART']);
        }

        // Handle UNTIL as DateTime object
        if (isset($ruleArray['UNTIL']) && $ruleArray['UNTIL'] instanceof DateTimeInterface) {
            $config->endDate = now()->parse($ruleArray['UNTIL']);
        }
    }

    /**
     * Parse frequency-specific parameters
     *
     * @param  RRuleConfigData  $config  The configuration to update
     * @param  array<string, mixed>  $ruleArray  The rule array
     * @param  RecurrenceFrequency  $frequency  The frequency type
     */
    private function parseFrequencySpecificParams(
        RRuleConfigData $config,
        array $ruleArray,
        RecurrenceFrequency $frequency
    ): void {
        switch ($frequency) {
            case RecurrenceFrequency::WEEKLY:
                if (isset($ruleArray['BYDAY'])) {
                    $config->byDay = $this->ensureArray($ruleArray['BYDAY']);
                }

                break;

            case RecurrenceFrequency::MONTHLY:
                if (isset($ruleArray['BYDAY'])) {
                    $config->byDay = $this->ensureArray($ruleArray['BYDAY']);
                }
                if (isset($ruleArray['BYMONTHDAY'])) {
                    $config->byMonthDay = $this->ensureArray($ruleArray['BYMONTHDAY']);
                }
                if (isset($ruleArray['BYSETPOS'])) {
                    $config->bySetPos = array_map(intval(...), $this->ensureArray($ruleArray['BYSETPOS']));
                }

                break;

            case RecurrenceFrequency::YEARLY:
                if (isset($ruleArray['BYMONTH'])) {
                    $config->byMonth = $this->ensureArray($ruleArray['BYMONTH']);
                }
                if (isset($ruleArray['BYMONTHDAY'])) {
                    $config->byMonthDay = $this->ensureArray($ruleArray['BYMONTHDAY']);
                }

                break;
        }
    }

    private function ensureArray(mixed $value): array
    {
        return is_array($value) ? $value : explode(',', (string) $value);
    }

    public function getNextOccurrence(string $rrule, CarbonInterface $after): ?CarbonInterface
    {
        try {
            // Save timezone to ensure consistency in conversion
            $originalTimezone = $after->getTimezone()->getName();

            // For raw RRULE strings without context, we need to ensure DTSTART for test reliability
            $ruleObj = new RRule($rrule);
            $ruleArray = $ruleObj->getRule();

            $rawFrequency = (string) ($ruleArray['FREQ'] ?? '');
            $frequency = RecurrenceFrequency::tryFrom($rawFrequency);
            if (! $frequency instanceof RecurrenceFrequency) {
                throw new InvalidArgumentException("Unsupported recurrence frequency: {$rawFrequency}");
            }

            if (isset($ruleArray['COUNT']) && (int) $ruleArray['COUNT'] > self::MAX_COUNT) {
                throw new InvalidArgumentException('RRULE COUNT exceeds maximum allowed occurrences.');
            }

            // Add DTSTART if not present to ensure the rule respects our timeline
            if (! isset($ruleArray['DTSTART'])) {
                // Use the start of the $after date as the baseline
                $startDate = $after->copy()->startOfDay();
                $ruleArray['DTSTART'] = $startDate->toDateTime();
                $ruleObj = new RRule($ruleArray);
            } elseif ($ruleArray['DTSTART'] instanceof DateTimeInterface) {
                $dtStart = now()->parse($ruleArray['DTSTART']);
                if ($dtStart->year < self::MIN_ALLOWED_YEAR) {
                    throw new InvalidArgumentException('RRULE DTSTART is earlier than the minimum allowed year.');
                }

                // Prevent CPU/memory exhaustion when DTSTART is far in the past:
                // for unit-interval unbounded rules, advancing DTSTART preserves
                // the exact next occurrence after $after.
                $interval = (int) ($ruleArray['INTERVAL'] ?? 1);
                if (! isset($ruleArray['COUNT']) && $interval === 1 && $dtStart->diffInYears($after, false) > 2) {
                    $advancedStart = match ($frequency) {
                        RecurrenceFrequency::DAILY => $after->copy()->subDays(2),
                        RecurrenceFrequency::WEEKLY => $after->copy()->subWeeks(2),
                        RecurrenceFrequency::MONTHLY => $after->copy()->subMonths(2),
                        RecurrenceFrequency::YEARLY => $after->copy()->subYears(2),
                    };

                    $ruleArray = $this->pinSelectorsImpliedByStart($ruleArray, $ruleArray['DTSTART'], $frequency);
                    $advancedStart = $advancedStart
                        ->setTimezone($dtStart->getTimezone())
                        ->setTime($dtStart->hour, $dtStart->minute, $dtStart->second);

                    // A start on a DST gap day shifts the time every occurrence inherits; the day before has no gap.
                    if ($advancedStart->format('H:i:s') !== $dtStart->format('H:i:s')) {
                        $advancedStart = $advancedStart->subDay()->setTime($dtStart->hour, $dtStart->minute, $dtStart->second);
                    }

                    $ruleArray['DTSTART'] = $advancedStart->toDateTime();
                    $ruleObj = new RRule($ruleArray);
                } elseif (! isset($ruleArray['COUNT']) && $dtStart->diffInYears($after, false) > 50) {
                    throw new InvalidArgumentException('RRULE DTSTART is too far in the past to safely evaluate.');
                }
            }

            // Get the next occurrence
            $next = $ruleObj->getOccurrencesAfter($after->toDateTime(), true, 1);

            // Return null if no occurrences found
            if (empty($next)) {
                return null;
            }

            // Return Carbon instance in the original timezone
            return now()->parse($next[0])->setTimezone($originalTimezone);
        } catch (Throwable $e) {
            Log::error('Failed to get next occurrence', [
                'rrule' => $rrule,
                'after' => $after->format('Y-m-d H:i:s T'),
                'error' => $e->getMessage(),
            ]);

            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.failed_to_get_next_occurrence', ['message' => $e->getMessage()]), $e->getCode(), previous: $e);
        }
    }

    public function calculateNextOccurrence(CustomReportSchedule $schedule, ?CarbonInterface $after = null): ?CarbonInterface
    {
        // Ensure $after is in UTC for consistent database operations
        $after ??= now('UTC');
        if ($after->getTimezone()->getName() !== 'UTC') {
            $after = $after->copy()->setTimezone('UTC');
        }

        // If no RRULE or inactive, return null
        if (empty($schedule->rrule) || ! $schedule->isActive()) {
            return null;
        }

        // Get the schedule's timezone
        $scheduleTimezone = Timezone::getEffectiveTimezone($schedule);

        // Rebuild the RRULE with proper DTSTART using the shared method
        $completeRRule = $this->rebuildRRuleWithScheduleDateTime($schedule, $scheduleTimezone);

        // Convert $after to the schedule's timezone before finding the next occurrence
        $afterInScheduleTimezone = $after->copy()->setTimezone($scheduleTimezone);

        // Find the next occurrence using the complete rule
        $nextOccurrence = $this->getNextOccurrence($completeRRule, $afterInScheduleTimezone);

        // Convert back to UTC for database storage
        return $nextOccurrence?->setTimezone('UTC');
    }

    public function getScheduleOccurrences(CustomReportSchedule $schedule, int $limit = 10): array
    {
        if (empty($schedule->rrule)) {
            return [];
        }

        try {
            // Get the schedule's timezone
            $scheduleTimezone = Timezone::getEffectiveTimezone($schedule);

            // Rebuild the RRULE with proper DTSTART using the shared method
            $completeRRule = $this->rebuildRRuleWithScheduleDateTime($schedule, $scheduleTimezone);
            $ruleObj = new RRule($completeRRule);
            $occurrences = $ruleObj->getOccurrences($limit);

            return array_map(fn (DateTimeInterface | WeekDay | Month | string | int | float | null $occurrence): CarbonInterface =>
                // Create a Carbon instance in schedule's timezone
                // Time is already correct from the RRULE DTSTART, no need to apply it again
                now()->parse($occurrence)->setTimezone($scheduleTimezone), $occurrences);
        } catch (Throwable $e) {
            Log::error('Failed to get schedule occurrences', [
                'schedule_id' => $schedule->getKey() ?? 'unknown',
                'rrule' => $schedule->rrule,
                'timezone' => $scheduleTimezone ?? 'unknown',
                'error' => $e->getMessage(),
            ]);

            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.failed_to_get_occurrences', ['message' => $e->getMessage()]), $e->getCode(), previous: $e);
        }
    }

    private function validateConfig(RRuleConfigData $config): void
    {
        if (! $config->frequency) {
            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.frequency_required'));
        }

        if ($config->interval !== null && ($config->interval < 1 || $config->interval > self::MAX_INTERVAL)) {
            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.invalid_interval'));
        }

        if ($config->count !== null && ($config->count < 1 || $config->count > self::MAX_COUNT)) {
            throw new InvalidArgumentException('RRULE COUNT must be between 1 and ' . self::MAX_COUNT . '.');
        }

        if ($config->startDate instanceof CarbonInterface && $config->startDate->year < self::MIN_ALLOWED_YEAR) {
            throw new InvalidArgumentException('Schedule start date is earlier than the minimum allowed year.');
        }

        if ($config->startDate instanceof CarbonInterface && $config->endDate instanceof CarbonInterface && $config->startDate->isAfter($config->endDate)) {
            throw new InvalidArgumentException(__('data-lens::data-lens.service_errors.invalid_date_range'));
        }
    }

    /**
     * php-rrule fills in omitted day/month selectors from DTSTART, so they must be written
     * into the rule before DTSTART moves, or the moved date decides them instead.
     *
     * @param  array<string, mixed>  $ruleArray
     * @return array<string, mixed>
     */
    private function pinSelectorsImpliedByStart(array $ruleArray, DateTimeInterface $start, RecurrenceFrequency $frequency): array
    {
        $isSet = fn (string $part): bool => ! in_array($ruleArray[$part] ?? null, [null, '', []], true);

        if ($isSet('BYWEEKNO') || $isSet('BYYEARDAY') || $isSet('BYMONTHDAY') || $isSet('BYDAY')) {
            return $ruleArray;
        }

        return match ($frequency) {
            RecurrenceFrequency::YEARLY => [
                ...$ruleArray,
                'BYMONTH' => $isSet('BYMONTH') ? $ruleArray['BYMONTH'] : [(int) $start->format('n')],
                'BYMONTHDAY' => [(int) $start->format('j')],
            ],
            RecurrenceFrequency::MONTHLY => [...$ruleArray, 'BYMONTHDAY' => [(int) $start->format('j')]],
            RecurrenceFrequency::WEEKLY => [...$ruleArray, 'BYDAY' => [['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'][(int) $start->format('N') - 1]]],
            RecurrenceFrequency::DAILY => $ruleArray,
        };
    }

    private function rebuildRRuleWithScheduleDateTime(CustomReportSchedule $schedule, string $timezone): string
    {
        $time = $schedule->time;
        $config = $this->parseRRule($schedule->rrule);
        $rrule = $this->buildScheduleRRule($config, $schedule->start_date->toDateString(), $schedule->end_date?->toDateString(), $time, $timezone);

        [$hour, $minute] = explode(':', $time);
        $intendedTime = sprintf('%02d:%02d', $hour, $minute);
        $actualTime = $config->startDate->format('H:i');

        if ($intendedTime !== $actualTime) {
            Log::warning('Schedule time adjusted due to DST transition', [
                'schedule_id' => $schedule->getKey(),
                'intended_time' => $intendedTime,
                'actual_time' => $actualTime,
                'date' => $config->startDate->toDateString(),
                'timezone' => $timezone,
            ]);
        }

        return $rrule;
    }
}
