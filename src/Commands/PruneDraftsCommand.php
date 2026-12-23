<?php

declare(strict_types=1);

namespace Padmission\DataLens\Commands;

use Closure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Context;
use Padmission\DataLens\Builder\ReportWriter;
use Padmission\DataLens\Models\CustomReport;
use Padmission\DataLens\Support\TenantResolver;
use Padmission\DataLens\Support\Utils;
use Throwable;

class PruneDraftsCommand extends Command
{
    protected $signature = 'data-lens:prune-drafts {--days=14 : Delete drafts not updated in this many days}';

    protected $description = 'Delete drafts and working copies that nobody has touched recently';

    public function handle(ReportWriter $writer): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($days === false) {
            $this->error(__('data-lens::data-lens.builder.prune.invalid_days'));

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;
        $failed = 0;

        $writer->abandonedDrafts($cutoff)->lazyById()->each(function (CustomReport $draft) use ($writer, $cutoff, &$deleted, &$failed): void {
            try {
                $this->inTenantOf($draft, function () use ($writer, $draft, $cutoff, &$deleted): void {
                    $deleted += (int) $writer->discardAbandoned($draft, $cutoff);
                });
            } catch (Throwable $exception) {
                report($exception);
                $failed++;
            }
        });

        $this->info(__('data-lens::data-lens.builder.prune.deleted', ['count' => $deleted, 'days' => $days]));

        if ($failed > 0) {
            $this->error(__('data-lens::data-lens.builder.prune.failed', ['count' => $failed]));

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    private function inTenantOf(CustomReport $draft, Closure $callback): void
    {
        $tenantId = Utils::isTenantEnabled() ? $draft->getAttribute(Utils::getTenantKeyName()) : null;

        if ($tenantId === null) {
            $callback();

            return;
        }

        $contextKey = config('data-lens.tenant_context.key', 'tenant_id');
        $previous = Context::get($contextKey);

        TenantResolver::setTenantContext($tenantId);

        try {
            $callback();
        } finally {
            $previous === null ? TenantResolver::clearTenantContext() : TenantResolver::setTenantContext($previous);
        }
    }
}
