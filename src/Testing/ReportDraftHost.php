<?php

declare(strict_types=1);

namespace Padmission\DataLens\Testing;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

abstract class ReportDraftHost
{
    /**
     * @return class-string<Model>
     */
    abstract public function reportModel(): string;

    abstract public function creator(): Model & Authenticatable;

    abstract public function colleague(): Model & Authenticatable;

    /*
     * Override when the host's access rules read more than the signed-in
     * user, such as a current tenant.
     */
    public function actingAs(Authenticatable $user): void
    {
        Auth::setUser($user);
    }

    /**
     * Override when the host's models allowlist leaves its user model out.
     * The contract builds its drafts on this model.
     *
     * @return class-string<Model>|null
     */
    public function dataModel(): ?string
    {
        return null;
    }

    public function panelId(): ?string
    {
        return null;
    }

    /**
     * @return class-string|null
     */
    public function viewPage(): ?string
    {
        return null;
    }

    public function tenantKey(): ?string
    {
        return null;
    }

    public function currentTenantId(): mixed
    {
        return null;
    }
}
