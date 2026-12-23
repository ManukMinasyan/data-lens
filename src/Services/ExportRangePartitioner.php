<?php

declare(strict_types=1);

namespace Padmission\DataLens\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ExportRangePartitioner
{
    private const int SWEEP_PAGE_SIZE = 10000;

    /** @return list<array{from: int|string, to: int|string}> */
    public function partition(Builder $query, int $chunkRows): array
    {
        $model = $query->getModel();
        $keyName = $model->getKeyName();
        $qualifiedKeyName = $model->getQualifiedKeyName();

        $ranges = [];
        $from = null;
        $last = null;
        $count = 0;

        $query->toBase()
            ->reorder()
            ->select([$qualifiedKeyName])
            ->orderedChunkById(
                self::SWEEP_PAGE_SIZE,
                function (Collection $rows) use (&$ranges, &$from, &$last, &$count, $keyName, $chunkRows): void {
                    foreach ($rows as $row) {
                        $id = $row->{$keyName};
                        $from ??= $id;
                        $last = $id;

                        if (++$count === $chunkRows) {
                            $ranges[] = ['from' => $from, 'to' => $last];
                            $from = null;
                            $count = 0;
                        }
                    }
                },
                column: $qualifiedKeyName,
                alias: $keyName,
            );

        if ($from !== null) {
            $ranges[] = ['from' => $from, 'to' => $last];
        }

        return $ranges;
    }
}
