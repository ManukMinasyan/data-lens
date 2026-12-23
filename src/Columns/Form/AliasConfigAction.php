<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class AliasConfigAction
{
    /**
     * Build the Configure Alias action
     */
    public function build(): Action
    {
        return Action::make('configureAlias')
            ->label(__('data-lens::data-lens.columns.configure_column_alias'))
            ->icon('heroicon-o-cog-6-tooth')
            ->tooltip(__('data-lens::data-lens.columns.configure_column_alias_tooltip'))
            ->badge(function (Get $get): ?string {
                $alias = $get('alias');
                $aliasValue = $alias['alias'] ?? null;

                return $aliasValue ? '✓' : null;
            })
            ->color(function (Get $get): string {
                $alias = $get('alias');
                $aliasValue = $alias['alias'] ?? null;

                return $aliasValue ? 'primary' : 'gray';
            })
            ->modalHeading(__('data-lens::data-lens.columns.configure_column_alias_heading'))
            ->modalDescription(__('data-lens::data-lens.columns.configure_column_alias_description'))
            ->modalSubmitActionLabel(__('data-lens::data-lens.columns.apply_settings'))
            ->modalWidth('md')
            ->slideOver()
            ->fillForm(function (Get $get): array {
                $alias = $get('alias');
                $label = $get('label');
                $relationship = $get('relationship');
                $field = $get('field');

                return [
                    'alias' => $alias ?: [],
                    'current_field_info' => [
                        'label' => $label,
                        'relationship' => $relationship,
                        'field' => $field,
                    ],
                ];
            })
            ->schema(fn (Get $get): array => [
                Placeholder::make('currentFieldInfo')
                    ->label(__('data-lens::data-lens.columns.current_field'))
                    ->content(function (Get $get) {
                        $info = $get('current_field_info');
                        $label = $info['label'] ?? 'Untitled';
                        $relationship = $info['relationship'] ?? null;
                        $field = $info['field'] ?? null;
                        if ($relationship && $field) {
                            return "$label → $relationship.$field";
                        }

                        if ($field) {
                            return "$label → $field";
                        }

                        return $label;
                    })
                    ->columnSpanFull(),

                Hidden::make('current_field_info')
                    ->dehydrated(false),

                TextInput::make('alias.alias')
                    ->label(__('data-lens::data-lens.columns.column_alias'))
                    ->placeholder(__('data-lens::data-lens.columns.column_alias_placeholder'))
                    ->helperText(__('data-lens::data-lens.columns.column_alias_helper'))
                    ->rules(ColumnValidationRules::aliasRules())
                    ->validationMessages([
                        'regex' => 'Alias must start with a letter or underscore, followed by letters, numbers, or underscores only',
                    ])
                    ->live()
                    ->columnSpanFull(),

                Grid::make(2)
                    ->schema([
                        Checkbox::make('alias.use_for_exports')
                            ->label(__('data-lens::data-lens.columns.use_in_exports'))
                            ->helperText(__('data-lens::data-lens.columns.use_in_exports_helper'))
                            ->live()
                            ->disabled(fn (Get $get): bool => empty($get('alias.alias'))),

                        Checkbox::make('alias.use_for_schedules')
                            ->label(__('data-lens::data-lens.columns.use_in_schedules'))
                            ->helperText(__('data-lens::data-lens.columns.use_in_schedules_helper'))
                            ->live()
                            ->disabled(fn (Get $get): bool => empty($get('alias.alias'))),
                    ])
                    ->columnSpanFull(),

                Placeholder::make('aliasPreview')
                    ->label(__('data-lens::data-lens.columns.preview'))
                    ->content(function (Get $get): string {
                        $aliasValue = $get('alias.alias');
                        if (empty($aliasValue)) {
                            return 'Enter an alias to see preview';
                        }

                        $useExports = $get('alias.use_for_exports');
                        $useSchedules = $get('alias.use_for_schedules');

                        $preview = [];
                        $preview[] = "API: {$aliasValue}";

                        if ($useExports) {
                            $preview[] = "Exports: {$aliasValue}";
                        }

                        if ($useSchedules) {
                            $preview[] = "Schedules: {$aliasValue}";
                        }

                        return implode(' • ', $preview);
                    })
                    ->visible(fn (Get $get): bool => ! empty($get('alias.alias')))
                    ->columnSpanFull(),
            ])
            ->action(function (array $data, Set $set): void {
                $set('alias', $data['alias'] ?? null);
            });
    }
}
