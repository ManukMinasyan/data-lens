<?php

declare(strict_types=1);

use Padmission\DataLens\Support\Utils;

it('returns false for tenant sharing when tenancy is disabled', function (): void {
    config()->set('data-lens.tenant_aware', false);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);

    expect(Utils::isTenantSharingEnabled())->toBeFalse();
    expect(Utils::isAutoShareWithTenant())->toBeFalse();
});

it('returns true for tenant sharing when explicitly enabled with tenancy', function (): void {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', true);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', false);

    expect(Utils::isTenantSharingEnabled())->toBeTrue();
    expect(Utils::isAutoShareWithTenant())->toBeFalse();
});

it('returns true for tenant sharing when auto-share is on', function (): void {
    config()->set('data-lens.tenant_aware', true);
    config()->set('data-lens.features.sharing.tenant_sharing_enabled', false);
    config()->set('data-lens.features.sharing.auto_share_with_tenant', true);

    expect(Utils::isTenantSharingEnabled())->toBeTrue();
    expect(Utils::isAutoShareWithTenant())->toBeTrue();
});
