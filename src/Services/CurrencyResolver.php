<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Support\Facades\Config;
use Padmission\DataLens\DataLens;

class CurrencyResolver
{
    public function getCurrentCurrency(): string
    {
        $resolver = DataLens::getCurrencyResolver();
        if (is_callable($resolver)) {
            $currency = call_user_func($resolver);

            if ($currency && is_string($currency) && preg_match('/^[A-Z]{3}$/', $currency)) {
                return $currency;
            }
        }

        $default = Config::get('data-lens.currency.default');

        if ($default && is_string($default) && preg_match('/^[A-Z]{3}$/', $default)) {
            return $default;
        }

        return 'USD';
    }
}
