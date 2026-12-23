<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;
use Throwable;
use WeakMap;

class CacheInvalidator
{
    /**
     * Tracks model classes already scheduled per active transaction record so
     * repeated writes inside one transaction invalidate once, while rolled-back
     * transactions or savepoints never leak into a later commit.
     *
     * @var WeakMap<object, array<string, true>>
     */
    private WeakMap $scheduledByTransaction;

    public function __construct(private readonly ReportCacheInvalidation $invalidation)
    {
        $this->scheduledByTransaction = new WeakMap;
    }

    public function invalidateFor(Model $model): void
    {
        $connection = $model->getConnection();
        $modelClass = $model::class;

        // afterCommit() attaches to the last open transaction on any connection,
        // so a write outside a transaction on this connection flushes now.
        if ($connection->transactionLevel() === 0) {
            $this->invalidateModel($modelClass);

            return;
        }

        $transactionRecord = $this->currentTransactionRecord($connection);

        // Open transactions on this connection, but none a commit callback applies to (such
        // as a test's wrapping transaction): Laravel's afterCommit() would run it now too.
        if ($transactionRecord === null && app()->bound('db.transactions')
            && method_exists(app('db.transactions'), 'callbackApplicableTransactions')) {
            $this->invalidateModel($modelClass);

            return;
        }

        if ($transactionRecord !== null) {
            $scheduled = $this->scheduledByTransaction[$transactionRecord] ?? [];
            if (isset($scheduled[$modelClass])) {
                return;
            }

            $scheduled[$modelClass] = true;
            $this->scheduledByTransaction[$transactionRecord] = $scheduled;
        }

        $callback = function () use ($modelClass): void {
            $this->invalidateModel($modelClass);
        };

        // Attach to this connection's own transaction: afterCommit() picks the last pending
        // transaction on any connection, so with transactions open on two connections a
        // rollback of the other one would discard the callback, or its commit run it early.
        if ($transactionRecord !== null && method_exists($transactionRecord, 'addCallback')) {
            $transactionRecord->addCallback($callback);

            return;
        }

        try {
            $connection->afterCommit($callback);
        } catch (RuntimeException) {
            $this->invalidateModel($modelClass);
        }
    }

    private function currentTransactionRecord(ConnectionInterface $connection): ?object
    {
        if (! app()->bound('db.transactions')) {
            return null;
        }

        $manager = app('db.transactions');
        if (! is_object($manager) || ! method_exists($manager, 'callbackApplicableTransactions')) {
            return null;
        }

        // The transactions afterCommit() callbacks may attach to (the testing manager leaves
        // out the test's own wrapping transaction), narrowed to this connection.
        $connectionName = method_exists($connection, 'getName') ? $connection->getName() : null;
        $record = $manager->callbackApplicableTransactions()
            ->last(fn (object $tx): bool => $connectionName === null || ($tx->connection ?? null) === $connectionName);

        return is_object($record) ? $record : null;
    }

    private function invalidateModel(string $modelClass): void
    {
        // This can run after PDO::commit(), so a throw must not abandon
        // remaining callbacks or make DB::transaction() retry a committed callback.
        try {
            $this->invalidation->invalidateModelClass($modelClass);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
