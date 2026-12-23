<?php

declare(strict_types=1);

it('does not define a filament-excel disk on the host application', function (): void {
    expect(config('filesystems.disks.filament-excel'))->toBeNull();
});
