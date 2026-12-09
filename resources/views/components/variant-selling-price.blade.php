@php
    $displayPrice = $unified && ! $custom ? $sharedPrice : $field->getState();
    $formattedPrice = \App\Models\QuantityFormatter::formatInput(is_numeric($displayPrice) ? (string) $displayPrice : null);
@endphp

@if ($unified && ! $custom)
    <x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
        <x-filament::input.wrapper :disabled="true">
            <x-filament::input
                type="text"
                :id="$getId()"
                :value="$formattedPrice"
                disabled
                readonly
                data-unified-selling-price
            />
        </x-filament::input.wrapper>
    </x-dynamic-component>
@elseif ($field->isDisabled())
    <x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
        <x-filament::input.wrapper :disabled="true">
            <x-filament::input
                type="text"
                :id="$getId()"
                :value="$formattedPrice"
                disabled
                readonly
            />
        </x-filament::input.wrapper>
    </x-dynamic-component>
@else
    {!! $field->toEmbeddedHtml() !!}
@endif
