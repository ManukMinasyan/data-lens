<?php

declare(strict_types=1);

namespace Padmission\DataLens\Filters\TableRepeater;

use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Services\ModelService;
use Padmission\DataLens\Support\MorphTargetResolver;
use Padmission\DataLens\Support\RelationshipPathSegment;

class RelationshipFilterBuilder
{
    public static function block(?string $baseModel = null): Block
    {
        return Block::make('relationship_expression')
            ->label(__('data-lens::data-lens.filters.relationship_filter'))
            ->icon('heroicon-o-link')
            ->columnSpanFull()
            ->schema(static::getSchema($baseModel))
            ->columns(3);
    }

    public static function getSchema(?string $baseModel = null): array
    {
        return [
            Grid::make(3)
                ->columnSpanFull()
                ->schema([
                    // First level relationship
                    static::buildParentRelationshipSelector($baseModel),

                    // Second level relationship
                    static::buildChildRelationshipSelector($baseModel),

                    // Third level relationship
                    static::buildThirdLevelRelationshipSelector($baseModel),
                ]),

            // Condition type selector (has/doesn't have)
            Select::make('condition_type')
                ->options([
                    'has' => __('data-lens::data-lens.filters.has'),
                    'doesnt_have' => __('data-lens::data-lens.filters.doesnt_have'),
                ])
                ->required()
                ->default('has')
                ->label(__('data-lens::data-lens.filters.condition_type')),

            // Directly embedded field conditions Builder
            static::buildFieldConditionsBuilder($baseModel),

            // Hidden field to maintain compatibility with existing backend code
            Hidden::make('relationship')
                ->dehydrated()
                ->afterStateHydrated(function (Get $get, Set $set): void {
                    $relationship = $get('relationship');
                    if (! $relationship) {
                        return;
                    }

                    $decoded = RelationshipPathSegment::decodedPath($relationship);

                    $levelKeys = [
                        ['parent_relationship', 'parent_morph_target'],
                        ['child_relationship', 'child_morph_target'],
                        ['third_level_relationship', 'third_level_morph_target'],
                    ];

                    foreach ($decoded as $index => [$relation, $morphTarget]) {
                        if (! isset($levelKeys[$index])) {
                            break;
                        }

                        [$relationKey, $morphKey] = $levelKeys[$index];
                        $set($relationKey, $relation);
                        $set($morphKey, $morphTarget);
                    }
                }),
        ];
    }

    protected static function buildParentRelationshipSelector(?string $baseModel): Select
    {
        return Select::make('parent_relationship')
            ->options(fn (): array => in_array($baseModel, [null, '', '0'], true)
                ? []
                : MorphTargetResolver::expandMorphRelations($baseModel, ModelService::getRelationships($baseModel, 'all')))
            ->required()
            ->live(onBlur: true)
            ->searchable()
            ->placeholder(__('data-lens::data-lens.filters.select_relationship'))
            ->label(__('data-lens::data-lens.filters.primary_relationship'))
            ->helperText(__('data-lens::data-lens.filters.first_level_relationship'))
            ->afterStateUpdated(function (Get $get, Set $set): void {
                // Reset child relationships when parent changes
                $set('child_relationship', null);
                $set('third_level_relationship', null);
                // Reset the related model conditions
                $set('fields', []);

                // Update the combined relationship field
                self::updateCombinedRelationship($get, $set);
            });
    }

    protected static function buildChildRelationshipSelector(?string $baseModel): Select
    {
        return Select::make('child_relationship')
            ->options(function (Get $get) use ($baseModel): array {
                if (in_array($baseModel, [null, '', '0'], true)) {
                    return [];
                }

                $parentRelationship = $get('parent_relationship');
                if (! $parentRelationship) {
                    return [];
                }

                $relatedModel = ModelService::getClassFromRelationship($baseModel, $parentRelationship);
                if (in_array($relatedModel, [null, '', '0'], true)) {
                    return [];
                }

                return MorphTargetResolver::expandMorphRelations($relatedModel, ModelService::getRelationships($relatedModel, 'all'));
            })
            ->placeholder(__('data-lens::data-lens.filters.select_nested_relationship'))
            ->label(__('data-lens::data-lens.filters.secondary_relationship'))
            ->helperText(__('data-lens::data-lens.filters.second_level_relationship'))
            ->searchable()
            ->live(onBlur: true)
            ->afterStateUpdated(function (Get $get, Set $set): void {
                // Reset third level when second level changes
                $set('third_level_relationship', null);
                // Reset the related model conditions
                $set('fields', []);

                // Update the combined relationship field
                self::updateCombinedRelationship($get, $set);
            })
            ->visible(fn (Get $get): bool => ! empty($get('parent_relationship')))
            ->dehydrated(fn (Get $get): bool => ! empty($get('parent_relationship')));
    }

    protected static function buildThirdLevelRelationshipSelector(?string $baseModel): Select
    {
        return Select::make('third_level_relationship')
            ->options(function (Get $get) use ($baseModel): array {
                if (in_array($baseModel, [null, '', '0'], true)) {
                    return [];
                }

                $parentRelationship = $get('parent_relationship');
                $childRelationship = $get('child_relationship');

                if (! $parentRelationship || ! $childRelationship) {
                    return [];
                }

                $fullPath = $parentRelationship . '.' . $childRelationship;
                $relatedModel = ModelService::getClassFromRelationship($baseModel, $fullPath);
                if (in_array($relatedModel, [null, '', '0'], true)) {
                    return [];
                }

                return ModelService::getRelationships($relatedModel, 'all');
            })
            ->placeholder(__('data-lens::data-lens.filters.select_deeper_relationship'))
            ->label(__('data-lens::data-lens.filters.tertiary_relationship'))
            ->helperText(__('data-lens::data-lens.filters.third_level_relationship'))
            ->searchable()
            ->live(onBlur: true)
            ->visible(fn (Get $get): bool => ! empty($get('parent_relationship')) && ! empty($get('child_relationship')))
            ->dehydrated(fn (Get $get): bool => ! empty($get('parent_relationship')) && ! empty($get('child_relationship')))
            ->afterStateUpdated(function (Get $get, Set $set): void {
                // Reset the related model conditions
                $set('fields', []);

                // Update the combined relationship field
                self::updateCombinedRelationship($get, $set);
            });
    }

    protected static function buildFieldConditionsBuilder(?string $baseModel): Section
    {
        return Section::make(__('data-lens::data-lens.filters.field_conditions'))
            ->schema([
                Builder::make('fields')
                    ->blocks(function (Get $get) use ($baseModel): array {
                        $relatedModel = static::getRelatedModel($get, $baseModel);

                        if (in_array($relatedModel, [null, '', '0'], true)) {
                            return [];
                        }

                        return [
                            FieldFilterBuilder::block($relatedModel),
                        ];
                    })
                    ->blockNumbers(false)
                    ->label(__('data-lens::data-lens.filters.field_conditions'))
                    ->helperText(__('data-lens::data-lens.filters.field_conditions_helper'))
                    ->addActionLabel(__('data-lens::data-lens.filters.add_field_condition'))
                    ->columnSpanFull()
                    ->hiddenLabel(),
            ])
            ->description(function (Get $get): string {
                $parentRelationship = $get('parent_relationship');
                if (! $parentRelationship) {
                    return '';
                }

                $childRelationship = $get('child_relationship');
                $thirdLevelRelationship = $get('third_level_relationship');

                $path = $parentRelationship;
                if ($childRelationship) {
                    $path .= ' → ' . $childRelationship;
                    if ($thirdLevelRelationship) {
                        $path .= ' → ' . $thirdLevelRelationship;
                    }
                }

                return __('data-lens::data-lens.filters.configure_conditions_for', ['path' => $path]);
            })
            ->compact()
            ->collapsible()
            ->collapsed(false)
            ->visible(fn (Get $get): bool => ! empty($get('parent_relationship')))
            ->columnSpanFull();
    }

    private static function updateCombinedRelationship(Get $get, Set $set): void
    {
        $parentRelationship = $get('parent_relationship');
        $childRelationship = $get('child_relationship');
        $thirdLevelRelationship = $get('third_level_relationship');

        if (! $parentRelationship) {
            $set('relationship', null);

            return;
        }

        $relationship = $parentRelationship;

        if ($childRelationship) {
            $relationship .= '.' . $childRelationship;

            if ($thirdLevelRelationship) {
                $relationship .= '.' . $thirdLevelRelationship;
            }
        }

        $set('relationship', $relationship);
    }

    protected static function getRelatedModel(Get $get, ?string $baseModel): ?string
    {
        if (in_array($baseModel, [null, '', '0'], true)) {
            return null;
        }

        $parentRelationship = $get('parent_relationship');
        if (! $parentRelationship) {
            return null;
        }

        $relationship = $parentRelationship;

        if ($childRelationship = $get('child_relationship')) {
            $relationship .= '.' . $childRelationship;

            if ($thirdLevelRelationship = $get('third_level_relationship')) {
                $relationship .= '.' . $thirdLevelRelationship;
            }
        }

        $relatedModel = ModelService::getClassFromRelationship($baseModel, $relationship);

        return (in_array($relatedModel, [null, '', '0'], true)) ? null : $relatedModel;
    }
}
