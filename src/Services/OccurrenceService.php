<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Carbon\CarbonInterface;
use Carbon\Month;
use Carbon\WeekDay;
use DateTimeInterface;
use Illuminate\Support\Facades\Log;
use Padmission\DataLens\DataLens;
use RRule\RRule;
use Throwable;

class OccurrenceService
{
    public function getOccurrencesPreview(string $time, string $rrule, int $count = 5, ?string $timezone = null): array
    {
        if ($this->isEmptyRule($rrule)) {
            return [];
        }

        try {
            $time = $this->normalizeTime($time);
            $timezone = $this->resolveTimezone($timezone);

            $ruleWithCorrectStartTime = $this->buildRuleWithScheduledTime($rrule, $time, $timezone);
            $futureOccurrences = $this->getFutureOccurrences($ruleWithCorrectStartTime, $count, $timezone);

            return $this->formatOccurrences($futureOccurrences, $timezone);
        } catch (Throwable $e) {
            Log::error('Failed to parse RRULE for preview', [
                'rrule' => $rrule,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    private function isEmptyRule(string $rrule): bool
    {
        return $rrule === '' || $rrule === '0';
    }

    private function normalizeTime(string $time): string
    {
        return $time !== '' && $time !== '0' ? $time : '08:00';
    }

    private function resolveTimezone(?string $timezone): string
    {
        $normalizedTimezone = in_array($timezone, [null, '', '0'], true)
            ? DataLens::getTimezone()
            : $timezone;

        if (! $this->isValidTimezone($normalizedTimezone)) {
            Log::warning('Invalid timezone provided for occurrence preview', [
                'timezone' => $normalizedTimezone,
                'fallback' => DataLens::getTimezone(),
            ]);

            return DataLens::getTimezone();
        }

        return $normalizedTimezone;
    }

    private function isValidTimezone(string $timezone): bool
    {
        return in_array($timezone, timezone_identifiers_list(), true);
    }

    private function buildRuleWithScheduledTime(string $rrule, string $time, string $timezone): RRule
    {
        $rruleService = app(RRuleService::class);
        $config = $rruleService->parseRRule($rrule);

        // The form stores the chosen dates as midnight in the app timezone, so read them there rather than as instants.
        $storedTimezone = $config->startDate?->getTimezone() ?? config('app.timezone');
        $startDate = $config->startDate?->toDateString() ?? now($timezone)->toDateString();
        $endDate = $config->endDate?->setTimezone($storedTimezone)->toDateString();

        return new RRule($rruleService->buildScheduleRRule($config, $startDate, $endDate, $time, $timezone));
    }

    private function getFutureOccurrences(RRule $rule, int $count, string $timezone): array
    {
        // Subtract 1 second to include occurrences happening at the current moment
        // due to RRule's exclusive behavior with getOccurrencesAfter
        $startingPoint = now($timezone)->subSecond()->toDateTimeImmutable();

        return $rule->getOccurrencesAfter($startingPoint, false, $count);
    }

    private function formatOccurrences(array $occurrences, string $timezone): array
    {
        $today = now($timezone)->startOfDay();
        $tomorrow = $today->copy()->addDay();

        return array_map(
            fn (DateTimeInterface | WeekDay | Month | string | int | float | null $occurrence): array => $this->formatSingleOccurrence($occurrence, $timezone, $today, $tomorrow),
            $occurrences
        );
    }

    private function formatSingleOccurrence(DateTimeInterface | WeekDay | Month | string | int | float | null $occurrence, string $timezone, CarbonInterface $today, CarbonInterface $tomorrow): array
    {
        $date = now()->parse($occurrence)->setTimezone($timezone);
        $occurrenceDay = $date->copy()->startOfDay();

        return [
            'formatted_date' => $date->format('D, M j, Y'),
            'formatted_time' => $date->format('g:i A'),
            'formatted_time_with_tz' => $date->format('g:i A T'),
            'timezone' => $timezone,
            'timezone_abbr' => $date->format('T'),
            'is_today' => $occurrenceDay->equalTo($today),
            'is_tomorrow' => $occurrenceDay->equalTo($tomorrow),
            'days_diff' => $today->diffInDays($occurrenceDay, false),
            'timestamp' => $date->timestamp,
        ];
    }
}
