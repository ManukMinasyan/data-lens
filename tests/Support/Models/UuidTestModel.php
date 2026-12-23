<?php

declare(strict_types=1);

namespace Padmission\DataLens\Tests\Support\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class UuidTestModel extends Model
{
    use HasUuids;

    protected $table = 'uuid_test_models';

    protected $fillable = [
        'name',
        'email',
        'age',
    ];
}
