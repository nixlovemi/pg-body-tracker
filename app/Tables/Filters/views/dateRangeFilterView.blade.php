<div class="okipa-filter-date-range" role="group" aria-label="{{ $label }}">
    <span class="okipa-filter-date-range__label">{{ $label }}</span>

    <div class="okipa-filter-date-range__field">
        <input type="text"
            id="okf-{{ $filter->identifier }}-start" name="okf-{{ $filter->identifier }}-start"
            wire:model="selectedFilters.{{ $filter->identifier }}.start"
            {{ $attributes->except(['placeholder', 'aria-label'])->class(['form-control', 'form-control-user', 'jq-datepicker', ...$class]) }}
            maxlength="10" onchange="this.dispatchEvent(new InputEvent('input'))"
            aria-label="{{ __('messages.okipaDateRangePlaceholderStart') }}"
            placeholder="{{ __('messages.okipaDateRangePlaceholderStart') }}"
        />
    </div>

    <span class="okipa-filter-date-range__separator" aria-hidden="true">-</span>

    <div class="okipa-filter-date-range__field">
        <input type="text"
            id="okf-{{ $filter->identifier }}-end" name="okf-{{ $filter->identifier }}-end"
            wire:model="selectedFilters.{{ $filter->identifier }}.end"
            {{ $attributes->except(['placeholder', 'aria-label'])->class(['form-control', 'form-control-user', 'jq-datepicker', ...$class]) }}
            maxlength="10" onchange="this.dispatchEvent(new InputEvent('input'))"
            aria-label="{{ __('messages.okipaDateRangePlaceholderEnd') }}"
            placeholder="{{ __('messages.okipaDateRangePlaceholderEnd') }}"
        />
    </div>
</div>
