<?php

declare(strict_types=1);

use Livewire\Livewire;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Resources\CustomReportResource\Pages\ViewCustomReport;
use Padmission\DataLens\Resources\CustomReportResource\RelationManagers\ResultsRelationManager;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('ResultsRelationManager Default Key Sort', function () {
    test('disables default key sort to prevent ORDER BY on non-existent id columns', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        $report = CustomReport::factory()->create([
            'creator_id' => $user->id,
        ]);

        $component = Livewire::test(ResultsRelationManager::class, [
            'ownerRecord' => $report,
            'pageClass' => ViewCustomReport::class,
        ]);

        $table = $component->instance()->getTable();

        expect($table->hasDefaultKeySort())->toBeFalse();
    });
});
