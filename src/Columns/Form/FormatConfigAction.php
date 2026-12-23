<?php

declare(strict_types=1);

namespace Padmission\DataLens\Columns\Form;

use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Padmission\DataLens\Enums\ColumnType;

class FormatConfigAction
{
    private const string THOUSANDS_SEPARATOR_NONE = 'none';

    public function build(): Action
    {
        return Action::make('configureFormat')
            ->label(__('data-lens::data-lens.format.configure_format'))
            ->icon('heroicon-o-paint-brush')
            ->tooltip(__('data-lens::data-lens.format.configure_formatting_options'))
            ->badge(function (Get $get): ?string {
                $format = $get('format') ?? [];

                if (! is_array($format)) {
                    return null;
                }

                $count = count(array_filter(
                    $format,
                    fn ($value, $key): bool => $key === 'thousands_separator'
                        ? $value !== null
                        : ! empty($value) && $value !== false,
                    ARRAY_FILTER_USE_BOTH,
                ));

                return $count > 0 ? (string) $count : null;
            })
            ->color(function (Get $get): string {
                $format = $get('format') ?? [];

                if (! is_array($format)) {
                    return 'gray';
                }

                $hasFormatting = array_filter(
                    $format,
                    fn ($value, $key): bool => $key === 'thousands_separator'
                        ? $value !== null
                        : ! empty($value) && $value !== false,
                    ARRAY_FILTER_USE_BOTH,
                ) !== [];

                return $hasFormatting ? 'primary' : 'gray';
            })
            ->modalHeading(__('data-lens::data-lens.format.configure_column_formatting'))
            ->modalDescription(__('data-lens::data-lens.format.customize_display'))
            ->modalSubmitActionLabel(__('data-lens::data-lens.format.apply_format'))
            ->modalWidth('4xl')
            ->slideOver()
            ->fillForm(function (Get $get): array {
                $format = $get('format') ?? [];

                if (! is_array($format)) {
                    return [];
                }

                return $this->mapThousandsSeparatorForForm($format);
            })
            ->schema(function (Get $get): array {
                $type = $get('type');

                // If no type is selected, show a message
                if (empty($type)) {
                    return [
                        Placeholder::make('no_type_selected')
                            ->content(__('data-lens::data-lens.format.select_type_first'))
                            ->columnSpanFull()
                            ->extraAttributes(['class' => 'text-center py-8']),
                    ];
                }

                return [
                    Placeholder::make('type_info')
                        ->content(function () use ($type): string {
                            $typeString = $type instanceof ColumnType ? $type->value : $type;

                            return __('data-lens::data-lens.format.formatting_options_for', ['type' => ucfirst($typeString)]);
                        })
                        ->columnSpanFull(),

                    Section::make(__('data-lens::data-lens.format.display_options'))
                        ->schema([
                            Grid::make(2)
                                ->schema([
                                    Select::make('color')
                                        ->label(__('data-lens::data-lens.format.text_color'))
                                        ->options([
                                            'danger' => __('data-lens::data-lens.format.danger_red'),
                                            'gray' => __('data-lens::data-lens.format.gray'),
                                            'info' => __('data-lens::data-lens.format.info_blue'),
                                            'primary' => __('data-lens::data-lens.format.primary'),
                                            'success' => __('data-lens::data-lens.format.success_green'),
                                            'warning' => __('data-lens::data-lens.format.warning_yellow'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.default')),

                                    Placeholder::make('badge_info')
                                        ->content(__('data-lens::data-lens.format.badge_info'))
                                        ->extraAttributes(['style' => 'color: #6b7280; font-size: 0.875rem; font-style: italic;']),
                                ]),

                            Grid::make(3)
                                ->schema([
                                    TextInput::make('prefix')
                                        ->label(__('data-lens::data-lens.format.prefix'))
                                        ->placeholder(__('data-lens::data-lens.format.prefix_placeholder')),

                                    TextInput::make('suffix')
                                        ->label(__('data-lens::data-lens.format.suffix'))
                                        ->placeholder(__('data-lens::data-lens.format.suffix_placeholder')),

                                    Select::make('size')
                                        ->label(__('data-lens::data-lens.format.text_size'))
                                        ->options([
                                            'xs' => __('data-lens::data-lens.format.extra_small'),
                                            'sm' => __('data-lens::data-lens.format.small_default'),
                                            'md' => __('data-lens::data-lens.format.medium'),
                                            'lg' => __('data-lens::data-lens.format.large'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.small_default')),
                                ]),
                        ]),

                    Section::make(__('data-lens::data-lens.format.typography'))
                        ->schema([
                            Grid::make(2)
                                ->schema([
                                    Select::make('weight')
                                        ->label(__('data-lens::data-lens.format.font_weight'))
                                        ->options([
                                            'thin' => __('data-lens::data-lens.format.thin'),
                                            'extralight' => __('data-lens::data-lens.format.extra_light'),
                                            'light' => __('data-lens::data-lens.format.light'),
                                            'normal' => __('data-lens::data-lens.format.normal_default'),
                                            'medium' => __('data-lens::data-lens.format.medium'),
                                            'semibold' => __('data-lens::data-lens.format.semi_bold'),
                                            'bold' => __('data-lens::data-lens.format.bold'),
                                            'extrabold' => __('data-lens::data-lens.format.extra_bold'),
                                            'black' => __('data-lens::data-lens.format.black'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.normal')),

                                    Select::make('family')
                                        ->label(__('data-lens::data-lens.format.font_family'))
                                        ->options([
                                            'sans' => __('data-lens::data-lens.format.sans_serif_default'),
                                            'serif' => __('data-lens::data-lens.format.serif'),
                                            'mono' => __('data-lens::data-lens.format.monospace'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.sans_serif')),
                                ]),
                        ]),

                    Section::make(__('data-lens::data-lens.format.icon_settings'))
                        ->schema([
                            Grid::make(2)
                                ->schema([
                                    TextInput::make('icon')
                                        ->label(__('data-lens::data-lens.format.icon'))
                                        ->placeholder(__('data-lens::data-lens.format.icon_placeholder'))
                                        ->helperText(__('data-lens::data-lens.format.heroicon_name')),

                                    Select::make('icon_position')
                                        ->label(__('data-lens::data-lens.format.icon_position'))
                                        ->options([
                                            'before' => __('data-lens::data-lens.format.before_text'),
                                            'after' => __('data-lens::data-lens.format.after_text'),
                                        ])
                                        ->default('before')
                                        ->visible(fn (Get $get): bool => ! empty($get('icon'))),
                                ]),

                            Select::make('icon_color')
                                ->label(__('data-lens::data-lens.format.icon_color'))
                                ->options([
                                    'danger' => __('data-lens::data-lens.format.danger_red'),
                                    'gray' => __('data-lens::data-lens.format.gray'),
                                    'info' => __('data-lens::data-lens.format.info_blue'),
                                    'primary' => __('data-lens::data-lens.format.primary'),
                                    'success' => __('data-lens::data-lens.format.success_green'),
                                    'warning' => __('data-lens::data-lens.format.warning_yellow'),
                                ])
                                ->placeholder(__('data-lens::data-lens.format.same_as_text'))
                                ->visible(fn (Get $get): bool => ! empty($get('icon'))),
                        ]),

                    Section::make(__('data-lens::data-lens.format.text_formatting'))
                        ->schema([
                            Grid::make(3)
                                ->schema([
                                    TextInput::make('limit')
                                        ->label(__('data-lens::data-lens.format.character_limit'))
                                        ->numeric()
                                        ->placeholder(__('data-lens::data-lens.format.no_limit')),

                                    TextInput::make('words')
                                        ->label(__('data-lens::data-lens.format.word_limit'))
                                        ->numeric()
                                        ->placeholder(__('data-lens::data-lens.format.no_limit')),

                                    TextInput::make('line_clamp')
                                        ->label(__('data-lens::data-lens.format.line_clamp'))
                                        ->numeric()
                                        ->placeholder(__('data-lens::data-lens.format.no_limit')),
                                ]),

                            Grid::make(2)
                                ->schema([
                                    Checkbox::make('wrap')
                                        ->label(__('data-lens::data-lens.format.wrap_text'))
                                        ->helperText(__('data-lens::data-lens.format.wrap_text_help')),

                                    Checkbox::make('html')
                                        ->label(__('data-lens::data-lens.format.render_html'))
                                        ->helperText(__('data-lens::data-lens.format.render_html_help'))
                                        ->visible(fn (): bool => (bool) config('data-lens.features.allow_html_column_format', true)),
                                ]),
                        ])
                        ->visible(function () use ($type): bool {
                            if ($type instanceof ColumnType) {
                                return $type === ColumnType::TEXT;
                            }

                            return in_array($type, ['text', 'string']);
                        }),

                    Section::make(__('data-lens::data-lens.format.numeric_formatting'))
                        ->schema([
                            Grid::make(3)
                                ->schema([
                                    TextInput::make('decimal_places')
                                        ->label(__('data-lens::data-lens.format.decimal_places'))
                                        ->numeric()
                                        ->placeholder(__('data-lens::data-lens.format.auto')),

                                    TextInput::make('locale')
                                        ->label(__('data-lens::data-lens.format.locale'))
                                        ->placeholder(__('data-lens::data-lens.format.locale_placeholder')),

                                    TextInput::make('divide_by')
                                        ->label(__('data-lens::data-lens.format.divide_by'))
                                        ->numeric()
                                        ->placeholder(__('data-lens::data-lens.format.divide_by_placeholder'))
                                        ->helperText(__('data-lens::data-lens.format.divide_by_help')),
                                ]),

                            Grid::make(2)
                                ->schema([
                                    Select::make('thousands_separator')
                                        ->label(__('data-lens::data-lens.format.thousands_separator'))
                                        ->options([
                                            self::THOUSANDS_SEPARATOR_NONE => __('data-lens::data-lens.format.thousands_separator_none'),
                                            ',' => __('data-lens::data-lens.format.thousands_separator_comma'),
                                            '.' => __('data-lens::data-lens.format.thousands_separator_period'),
                                            ' ' => __('data-lens::data-lens.format.thousands_separator_space'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.thousands_separator_placeholder')),

                                    TextInput::make('decimal_separator')
                                        ->label(__('data-lens::data-lens.format.decimal_separator'))
                                        ->placeholder(__('data-lens::data-lens.format.decimal_separator_placeholder'))
                                        ->helperText(__('data-lens::data-lens.format.decimal_separator_help'))
                                        ->maxLength(1),
                                ]),
                        ])
                        ->visible(function () use ($type): bool {
                            if ($type instanceof ColumnType) {
                                return in_array($type, [ColumnType::NUMBER, ColumnType::MONEY]);
                            }

                            return in_array($type, ['number', 'money']);
                        }),

                    Section::make(__('data-lens::data-lens.format.money_formatting'))
                        ->schema([
                            TextInput::make('currency')
                                ->label(__('data-lens::data-lens.format.currency_code'))
                                ->placeholder(__('data-lens::data-lens.format.currency_placeholder'))
                                ->maxLength(3)
                                ->helperText(__('data-lens::data-lens.format.currency_help')),
                        ])
                        ->visible(fn (): bool => $type instanceof ColumnType
                            ? $type === ColumnType::MONEY
                            : $type === 'money'),

                    Section::make(__('data-lens::data-lens.format.date_formatting'))
                        ->schema([
                            Grid::make(2)
                                ->schema([
                                    Select::make('date_format')
                                        ->label(__('data-lens::data-lens.format.date_format'))
                                        ->options([
                                            'date' => __('data-lens::data-lens.format.date_only'),
                                            'datetime' => __('data-lens::data-lens.format.date_and_time'),
                                            'time' => __('data-lens::data-lens.format.time_only'),
                                            'since' => __('data-lens::data-lens.format.time_since'),
                                        ])
                                        ->placeholder(__('data-lens::data-lens.format.default')),

                                    TextInput::make('date_format_custom')
                                        ->label(__('data-lens::data-lens.format.custom_format'))
                                        ->placeholder(__('data-lens::data-lens.format.custom_format_placeholder'))
                                        ->helperText(__('data-lens::data-lens.format.php_date_format')),
                                ]),

                            Checkbox::make('date_tooltip')
                                ->label(__('data-lens::data-lens.format.show_date_tooltip'))
                                ->helperText(__('data-lens::data-lens.format.show_date_tooltip_help')),
                        ])
                        ->visible(function () use ($type): bool {
                            if ($type instanceof ColumnType) {
                                return in_array($type, [ColumnType::DATE, ColumnType::DATE_TIME]);
                            }

                            return in_array($type, ['date', 'datetime', 'timestamp']);
                        }),

                    Section::make(__('data-lens::data-lens.format.copy_to_clipboard'))
                        ->schema([
                            Grid::make(2)
                                ->schema([
                                    Checkbox::make('copyable')
                                        ->label(__('data-lens::data-lens.format.allow_copy'))
                                        ->helperText(__('data-lens::data-lens.format.allow_copy_help')),

                                    TextInput::make('copy_message')
                                        ->label(__('data-lens::data-lens.format.copy_message'))
                                        ->placeholder(__('data-lens::data-lens.format.copy_message_placeholder'))
                                        ->visible(fn (Get $get): mixed => $get('copyable')),
                                ]),
                        ]),
                ];
            })
            ->action(function (array $data, Set $set): void {
                $filteredData = $this->filterFormatData($data);
                $set('format', $filteredData);

                $this->sendSuccessNotification($filteredData);
            });
    }

    private function mapThousandsSeparatorForForm(array $format): array
    {
        if (array_key_exists('thousands_separator', $format) && $format['thousands_separator'] === '') {
            $format['thousands_separator'] = self::THOUSANDS_SEPARATOR_NONE;
        }

        return $format;
    }

    private function filterFormatData(array $data): array
    {
        if (isset($data['thousands_separator']) && $data['thousands_separator'] === self::THOUSANDS_SEPARATOR_NONE) {
            $data['thousands_separator'] = '';
        }

        return array_filter(
            $data,
            fn ($value, $key): bool => $key === 'thousands_separator'
                ? $value !== null
                : $value !== null && $value !== '',
            ARRAY_FILTER_USE_BOTH
        );
    }

    private function sendSuccessNotification(array $filteredData): void
    {
        $optionCount = count($filteredData);
        $message = $optionCount > 0
            ? __('data-lens::data-lens.format.applied_options', ['count' => $optionCount])
            : __('data-lens::data-lens.format.cleared_options');

        Notification::make()
            ->title(__('data-lens::data-lens.format.configuration_saved'))
            ->body($message)
            ->success()
            ->duration(3000)
            ->send();
    }
}
