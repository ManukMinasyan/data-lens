<?php

declare(strict_types=1);

namespace Padmission\DataLens\Contracts;

use Illuminate\Database\Eloquent\Model;

interface UserDisplayFormatterContract
{
    public function __invoke(Model $user): string;
}
