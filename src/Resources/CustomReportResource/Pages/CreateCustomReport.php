<?php

namespace Padmission\DataLens\Resources\CustomReportResource\Pages;

use Filament\Resources\Pages\CreateRecord;
use Filament\Schemas\Components\Html;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Facades\FilamentView;
use Padmission\DataLens\Builder\DataLensRenderHook;
use Padmission\DataLens\Resources\CustomReportResource;
use Padmission\DataLens\Support\RelationshipPathSegment;
use Padmission\DataLens\Support\Utils;

class CreateCustomReport extends CreateRecord
{
    protected static string $resource = CustomReportResource::class;

    public function content(Schema $schema): Schema
    {
        $hostStart = FilamentView::renderHook(DataLensRenderHook::CREATE_PAGE_START, $this->getRenderHookScopes())->toHtml();

        if (blank(trim($hostStart))) {
            return $schema->components([
                $this->getFormContentComponent(),
            ]);
        }

        return $schema->components([
            Tabs::make(__('data-lens::data-lens.create_page.modes'))
                ->contained(false)
                ->id('report-start-mode')
                ->tabs([
                    Tab::make(__('data-lens::data-lens.create_page.describe'))
                        ->icon('heroicon-o-sparkles')
                        ->id('describe')
                        ->schema([Html::make($hostStart)]),

                    Tab::make(__('data-lens::data-lens.create_page.build_yourself'))
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->id('build')
                        ->schema([$this->getFormContentComponent()]),
                ]),
        ]);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $regularColumns = $data['columns'] ?? [];
        $aggregateColumns = $data['aggregate_columns'] ?? [];

        $regularColumns = array_map(static function (array $column): array {
            if (! empty($column['first_level_relationship'])) {
                $segments = [
                    RelationshipPathSegment::encodeSegment(
                        $column['first_level_relationship'],
                        $column['first_level_morph_target'] ?? null,
                    ),
                ];

                if (! empty($column['second_level_relationship'])) {
                    $segments[] = RelationshipPathSegment::encodeSegment(
                        $column['second_level_relationship'],
                        $column['second_level_morph_target'] ?? null,
                    );

                    if (! empty($column['third_level_relationship'])) {
                        $segments[] = RelationshipPathSegment::encodeSegment(
                            $column['third_level_relationship'],
                            $column['third_level_morph_target'] ?? null,
                        );
                    }
                }

                $column['relationship'] = implode('.', $segments);
            }

            unset(
                $column['first_level_relationship'],
                $column['second_level_relationship'],
                $column['third_level_relationship'],
                $column['first_level_morph_target'],
                $column['second_level_morph_target'],
                $column['third_level_morph_target'],
            );

            return $column;
        }, $regularColumns);

        $data['columns'] = array_merge($regularColumns, $aggregateColumns);

        unset($data['aggregate_columns']);

        if (isset($data['settings']['filters']['filter_groups'])) {
            $data['filters'] = $data['settings']['filters']['filter_groups'];
        }

        if (Utils::isAutoShareWithTenant()) {
            $data['shared_with_tenant'] = true;
        }

        return parent::mutateFormDataBeforeCreate($data);
    }
}
