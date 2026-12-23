<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Support\Facades\Config;
use Padmission\DataLens\DataLens;

class TimezoneResolver
{
    /**
     * Get the current timezone based on the resolver configuration or fallback to default
     */
    public function getCurrentTimezone(): string
    {
        // If a custom resolver is configured, use it to get tenant timezone
        $resolver = DataLens::getTimezoneResolver();
        if (is_callable($resolver)) {
            $timezone = call_user_func($resolver);

            // Validate that it's a valid timezone
            if ($timezone && in_array($timezone, timezone_identifiers_list())) {
                return $timezone;
            }
        }

        // Fall back to configured default
        return Config::get('data-lens.timezone.default', 'UTC');
    }

    /**
     * Get the effective timezone for a schedule, considering the schedule's
     * specific setting or falling back to the current tenant's timezone
     *
     * @param  object|null  $schedule  An object with an optional timezone property
     * @return string The timezone identifier
     */
    public function getEffectiveTimezone($schedule = null): string
    {
        // If schedule has a timezone, use it
        if ($schedule && ! empty($schedule->timezone)) {
            $timezone = $schedule->timezone;

            // Validate that it's a valid timezone
            if (in_array($timezone, timezone_identifiers_list())) {
                return $timezone;
            }
        }

        // Otherwise fall back to tenant/application timezone
        return $this->getCurrentTimezone();
    }
}
