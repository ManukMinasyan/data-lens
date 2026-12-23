<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Table;

use Filament\Tables\Columns\Column;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Padmission\DataLens\Columns\Table\Aggregate\AggregateColumn;
use Padmission\DataLens\Data\ColumnData;
use Padmission\DataLens\Enums\AggregateFunction;
use Padmission\DataLens\Enums\ColumnClassification;
use Padmission\DataLens\Enums\ColumnType;
use Padmission\DataLens\Services\ModelService;
use RuntimeException;

class FieldColumnFactory
{
    /**
     * @var array<class-string<ColumnInterface>, ColumnInterface>
     */
    private array $instanceCache = [];

    public function __construct(
        private readonly Container $container,
        private readonly TableColumnConfigurator $configurator,
    ) {}

    private function componentMap(ColumnType $type): string
    {
        return match ($type) {
            ColumnType::BADGE => BadgeColumn::class,
            ColumnType::MONEY => MoneyColumn::class,
            ColumnType::BOOLEAN => IconColumn::class,
            ColumnType::DATE, ColumnType::DATE_TIME => DateTimeColumn::class,
            default => TextColumn::class,
        };
    }

    /**
     * @throws BindingResolutionException
     */
    public function create(ColumnData $columnData, Model $dataModel, ?Collection $reportColumns = null): Column
    {
        if ($columnData->classification === ColumnClassification::FALLBACK) {
            $component = $this->container->make(FallbackColumn::class);
        } elseif ($columnData->classification === ColumnClassification::CALCULATED) {
            $component = $this->container->make(CalculatedColumn::class);
        } elseif ($columnData->aggregateFunction instanceof AggregateFunction) {
            $component = $this->container->make(AggregateColumn::class);
        } elseif (ModelService::isVirtualColumn($columnData->field)) {
            $component = $this->container->make(VirtualColumn::class);
        } else {
            $componentClass = $this->componentMap($columnData->type);

            // Reports saved before enum fields were classified as text still
            // carry type BOOLEAN for them. An icon column cannot format enum
            // state into its label, and would render every case as "true", so
            // honour the cast over the stored type.
            if ($componentClass === IconColumn::class && $this->configurator->fieldCastsToEnum($dataModel, $columnData)) {
                $componentClass = TextColumn::class;
            }

            if (! isset($this->instanceCache[$componentClass])) {
                $component = $this->container->make($componentClass);

                if (! $component instanceof ColumnInterface) {
                    throw new RuntimeException(__('data-lens::data-lens.exceptions.component_must_implement_interface', ['class' => $componentClass]));
                }

                $this->instanceCache[$componentClass] = $component;
            } else {
                $component = $this->instanceCache[$componentClass];
            }
        }

        if ($component instanceof AggregateColumn) {
            return $component->make($dataModel, $columnData, $reportColumns);
        }

        return $component->make($dataModel, $columnData);
    }
}
