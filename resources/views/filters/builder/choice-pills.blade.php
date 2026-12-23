@php
    $statePath = $getStatePath();
    $groups = $getGroups();
    $isCards = $isCards();
    $isDisabled = $isDisabled();
    $inputName = 'dlfb-' . md5($statePath);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <div class="dlfb-choice {{ $isCards ? 'dlfb-choice--cards' : '' }}">
        @foreach ($groups as $groupIndex => $group)
            @php($groupId = $inputName . '-g' . $groupIndex)
            <div class="dlfb-choice__group">
                @if (filled($group['label']))
                    <span id="{{ $groupId }}" class="dlfb-choice__title">{{ $group['label'] }}</span>
                @endif

                <div
                    role="radiogroup"
                    @if (filled($group['label'])) aria-labelledby="{{ $groupId }}" @else aria-label="{{ $getLabel() }}" @endif
                    class="dlfb-choice__options"
                >
                    @foreach ($group['options'] as $value => $label)
                        <label class="dlfb-pill {{ $isCards ? 'dlfb-pill--card' : '' }}" wire:key="{{ $inputName }}-{{ $value }}">
                            <input
                                type="radio"
                                class="dlfb-pill__input"
                                name="{{ $inputName }}"
                                value="{{ $value }}"
                                wire:model.live="{{ $statePath }}"
                                @disabled($isDisabled)
                            />
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        @endforeach
    </div>
</x-dynamic-component>
