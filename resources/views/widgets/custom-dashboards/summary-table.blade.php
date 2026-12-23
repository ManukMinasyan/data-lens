@php
    $heading = $this->getHeading();
    $columns = $this->getTableColumns();
    $data = $this->getTableData();
@endphp

<x-filament-widgets::widget>
    <x-filament::section :heading="$heading">
        @if (empty($columns) || $data->isEmpty())
            <div class="flex items-center justify-center p-6 text-sm text-gray-500 dark:text-gray-400">
                No summary data available. Configure a report summary in Data Lens first.
            </div>
        @else
            <div class="overflow-x-auto">
                <table class="w-full table-auto divide-y divide-gray-200 dark:divide-gray-700">
                    <thead>
                        <tr>
                            @foreach ($columns as $column)
                                <th scope="col" class="px-3 py-2 text-start text-sm font-medium text-gray-500 dark:text-gray-400">
                                    {{ $column['label'] }}
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($data as $row)
                            <tr>
                                @foreach ($columns as $column)
                                    <td class="px-3 py-2 text-sm text-gray-950 dark:text-white">
                                        {{ $this->formatCellValue($column['key'], $row[$column['key']] ?? null) }}
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
