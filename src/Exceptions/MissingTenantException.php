<?php

declare(strict_types=1);

namespace Padmission\DataLens\Exceptions;

use RuntimeException;

final class MissingTenantException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Tenant awareness is enabled but no tenant is resolvable. Set data-lens.tenant_context.allow_without_tenant to allow this context to report across tenants.');
    }
}
