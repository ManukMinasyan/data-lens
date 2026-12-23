<?php

declare(strict_types=1);

use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Tests\Fixtures\Models\User;

describe('User Sharing Features', function () {
    beforeEach(function () {
        config()->set('data-lens.tenant_aware', true);
    });

    test('individual user sharing works when enabled', function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', true);

        $creator = User::factory()->create();
        $sharedUser = User::factory()->create();
        $notSharedUser = User::factory()->create();

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);
        $report->users()->attach($sharedUser->id);

        expect($report->isAccessibleBy($sharedUser))->toBeTrue();
        expect($report->isAccessibleBy($notSharedUser))->toBeFalse();
    });

    test('user sharing is ignored when disabled', function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', false);

        $creator = User::factory()->create();
        $user = User::factory()->create();

        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);
        $report->users()->attach($user->id);

        expect($report->isAccessibleBy($user))->toBeFalse();
    });

    test('creator always has access regardless of sharing settings', function () {
        config()->set('data-lens.features.sharing.user_sharing_enabled', false);

        $creator = User::factory()->create();
        $report = CustomReport::factory()->create(['creator_id' => $creator->id]);

        expect($report->isAccessibleBy($creator))->toBeTrue();
    });
});
