<?php

declare(strict_types=1);

namespace Padmission\DataLens\Data;

use Carbon\CarbonInterface;
use Padmission\DataLens\Enums\DayPosition;
use Padmission\DataLens\Enums\Month;
use Padmission\DataLens\Enums\MonthlyPatternType;
use Padmission\DataLens\Enums\RecurrenceFrequency;
use Padmission\DataLens\Enums\WeekDay;
use Spatie\LaravelData\Data;

/**
 * Value object representing an RFC 5545 RRULE configuration
 *
 * This class provides a type-safe way to build and manipulate recurrence rules
 * used for scheduling recurring events.
 */
class RRuleConfigData extends Data
{
    /**
     * Default time for schedules
     */
    public const string DEFAULT_TIME = '08:00';

    /**
     * Default interval between recurring events
     */
    public const int DEFAULT_INTERVAL = 1;

    /**
     * @param  RecurrenceFrequency  $frequency  The recurrence frequency (daily, weekly, etc.)
     * @param  int|null  $interval  The interval between occurrences (e.g., every 2 weeks)
     * @param  int|null  $count  The total number of occurrences
     * @param  CarbonInterface|null  $startDate  The start date of the recurrence
     * @param  CarbonInterface|null  $endDate  The end date of the recurrence
     * @param  array<int, string>|null  $byDay  Weekdays the event occurs on (e.g., ['MO', 'WE', 'FR'])
     * @param  array<int, int>|null  $byMonthDay  Days of month the event occurs on (e.g., [1, 15])
     * @param  array<int, int>|null  $bySetPos  Positions within a time period (e.g., [1, -1] for first and last)
     * @param  array<int, int>|null  $byMonth  Months the event occurs on (e.g., [1, 6] for January and June)
     */
    public function __construct(
        // Core frequency settings
        public RecurrenceFrequency $frequency = RecurrenceFrequency::DAILY,
        public ?int $interval = self::DEFAULT_INTERVAL,
        public ?int $count = null,
        public ?CarbonInterface $startDate = null,
        public ?CarbonInterface $endDate = null,

        // Weekly frequency settings
        public ?array $byDay = null,

        // Monthly frequency settings
        public ?array $byMonthDay = null,
        public ?array $bySetPos = null,

        // Yearly frequency settings
        public ?array $byMonth = null,
    ) {}

    public static function getDefaultWeeklyDays(): array
    {
        return [WeekDay::MONDAY->value];
    }

    public static function getDefaultMonthlyConfig(): array
    {
        return [
            'type' => MonthlyPatternType::DATE->value,
            'days' => [1],
            'position' => DayPosition::FIRST->value,
            'day' => WeekDay::MONDAY->value,
        ];
    }

    public static function getDefaultYearlyConfig(): array
    {
        return [
            'months' => [1], // January
            'days' => [1],   // 1st day
        ];
    }

    public static function getDefaultMonthlyDays(): array
    {
        return self::getDefaultMonthlyConfig()['days'];
    }

    public static function getDefaultMonthlyDay(): string
    {
        return self::getDefaultMonthlyConfig()['day'];
    }

    public static function getDefaultYearlyMonths(): array
    {
        return self::getDefaultYearlyConfig()['months'];
    }

    public static function getDefaultYearlyDays(): array
    {
        return self::getDefaultYearlyConfig()['days'];
    }

    /**
     * Create a default configuration for a given frequency
     *
     * @param  RecurrenceFrequency  $frequency  The frequency to create defaults for
     * @return self The configured RRuleConfigData instance
     */
    public static function fromFrequency(RecurrenceFrequency $frequency): self
    {
        return match ($frequency) {
            RecurrenceFrequency::DAILY => new self(
                frequency: RecurrenceFrequency::DAILY,
                interval: self::DEFAULT_INTERVAL
            ),
            RecurrenceFrequency::WEEKLY => new self(
                frequency: RecurrenceFrequency::WEEKLY,
                interval: self::DEFAULT_INTERVAL,
                byDay: self::getDefaultWeeklyDays()
            ),
            RecurrenceFrequency::MONTHLY => new self(
                frequency: RecurrenceFrequency::MONTHLY,
                interval: self::DEFAULT_INTERVAL,
                byMonthDay: self::getDefaultMonthlyDays()
            ),
            RecurrenceFrequency::YEARLY => new self(
                frequency: RecurrenceFrequency::YEARLY,
                interval: self::DEFAULT_INTERVAL,
                byMonthDay: self::getDefaultYearlyDays(),
                byMonth: self::getDefaultYearlyMonths()
            )
        };
    }

    /**
     * Get a human-readable representation of this configuration
     *
     * @return string A natural language description of the recurrence pattern
     */
    public function toHumanReadable(): string
    {
        $description = match ($this->frequency) {
            RecurrenceFrequency::DAILY => 'Every day',
            RecurrenceFrequency::WEEKLY => $this->weeklyDescription(),
            RecurrenceFrequency::MONTHLY => $this->monthlyDescription(),
            RecurrenceFrequency::YEARLY => $this->yearlyDescription(),
        };

        $description = $this->appendIntervalDescription($description);
        $description = $this->appendDateRangeDescription($description);

        return $this->appendCountDescription($description);
    }

    /**
     * Append interval information to the description if interval > 1
     *
     * @param  string  $description  The base description to modify
     * @return string Updated description with interval information
     */
    private function appendIntervalDescription(string $description): string
    {
        if ($this->interval && $this->interval > 1) {
            return str_replace('Every ', "Every {$this->interval} ", $description);
        }

        return $description;
    }

    /**
     * Append date range information to the description
     *
     * @param  string  $description  The base description to modify
     * @return string Updated description with date range information
     */
    private function appendDateRangeDescription(string $description): string
    {
        if ($this->startDate instanceof CarbonInterface && $this->endDate instanceof CarbonInterface) {
            return $description . " from {$this->startDate->format('M j, Y')} to {$this->endDate->format('M j, Y')}";
        }

        if ($this->startDate instanceof CarbonInterface) {
            return $description . " starting {$this->startDate->format('M j, Y')}";
        }

        if ($this->endDate instanceof CarbonInterface) {
            return $description . " until {$this->endDate->format('M j, Y')}";
        }

        return $description;
    }

    /**
     * Append count information to the description if count is specified
     *
     * @param  string  $description  The base description to modify
     * @return string Updated description with count information
     */
    private function appendCountDescription(string $description): string
    {
        if ($this->count !== null && $this->count !== 0) {
            return $description . " for {$this->count} occurrences";
        }

        return $description;
    }

    /**
     * Get a description for weekly recurrence
     *
     * @return string Human-readable description of weekly recurrence
     */
    private function weeklyDescription(): string
    {
        if ($this->byDay === null || $this->byDay === []) {
            return 'Every week';
        }

        $dayNames = array_map($this->getDayName(...), $this->byDay);

        return 'Every week on ' . implode(', ', $dayNames);
    }

    /**
     * Get a description for monthly recurrence
     *
     * @return string Human-readable description of monthly recurrence
     */
    private function monthlyDescription(): string
    {
        if ($this->byMonthDay !== null && $this->byMonthDay !== []) {
            $days = implode(', ', $this->byMonthDay);

            return "Every month on day(s) $days";
        }

        if ($this->byDay !== null && $this->byDay !== [] && ($this->bySetPos !== null && $this->bySetPos !== [])) {
            $days = implode(', ', array_map($this->getDayName(...), $this->byDay));
            $positions = implode(', ', array_map($this->getPositionName(...), $this->bySetPos));

            return "Every month on the $positions $days";
        }

        return 'Every month';
    }

    /**
     * Get a description for yearly recurrence
     *
     * @return string Human-readable description of yearly recurrence
     */
    private function yearlyDescription(): string
    {
        if ($this->byMonth !== null && $this->byMonth !== [] && ($this->byMonthDay !== null && $this->byMonthDay !== [])) {
            $months = implode(', ', array_map($this->getMonthName(...), $this->byMonth));
            $days = implode(', ', $this->byMonthDay);

            return "Every year on day(s) $days of $months";
        }

        if ($this->byMonth !== null && $this->byMonth !== []) {
            $months = implode(', ', array_map($this->getMonthName(...), $this->byMonth));

            return "Every year in $months";
        }

        if ($this->byMonthDay !== null && $this->byMonthDay !== []) {
            $days = implode(', ', $this->byMonthDay);

            return "Every year on day(s) $days of each month";
        }

        return 'Every year';
    }

    /**
     * Get the human-readable name for a day abbreviation
     *
     * @param  string  $day  The day abbreviation (e.g., 'MO', 'TU')
     * @return string The human-readable day name
     */
    private function getDayName(string $day): string
    {
        $weekDay = WeekDay::tryFrom($day);

        return $weekDay instanceof WeekDay ? $weekDay->getLabel() : $day;
    }

    /**
     * Get the human-readable name for a position value
     *
     * @param  int  $position  The position value (e.g., 1, 2, -1)
     * @return string The human-readable position name
     */
    private function getPositionName(int $position): string
    {
        $dayPosition = DayPosition::tryFrom($position);
        $label = $dayPosition instanceof DayPosition ? $dayPosition->label() : null;

        return $label !== null ? strtolower($label) : (string) $position;
    }

    /**
     * Get the human-readable name for a month number
     *
     * @param  int|string  $month  The month number (1-12)
     * @return string The human-readable month name
     */
    private function getMonthName(int | string $month): string
    {
        $monthInt = is_string($month) ? (int) $month : $month;
        $monthEnum = Month::tryFrom($monthInt);

        return $monthEnum instanceof Month ? $monthEnum->getLabel() : (string) $month;
    }
}
