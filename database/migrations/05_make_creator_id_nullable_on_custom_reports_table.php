<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $table = config('data-lens.table_names.custom_reports');

        $creatorId = collect(Schema::getColumns($table))->firstWhere('name', 'creator_id');

        if ($creatorId === null || $creatorId['nullable']) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint): void {
            $blueprint->foreignId('creator_id')->nullable()->change();
        });
    }
};
