{{-- "and" / "or" between two items. Follows a logic switch the moment it's clicked. --}}
<span
    class="dlfb-connector dlfb-connector--{{ $logic }}"
    x-bind:class="{ 'dlfb-connector--and': logic('{{ $scope }}', '{{ $logic }}') === 'and', 'dlfb-connector--or': logic('{{ $scope }}', '{{ $logic }}') === 'or' }"
    x-text="labels[logic('{{ $scope }}', '{{ $logic }}')]"
>{{ __('data-lens::data-lens.filter_builder.outline.' . $logic) }}</span>
