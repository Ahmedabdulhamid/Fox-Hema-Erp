<section class="fox-inventory-panel fox-bulk-adjustment" wire:key="bulk-{{ $bulkSnapshot['uuid'] }}"
    x-data="{
        entries: $wire.entangle('bulkEntries'),
        costRequirements: @js($bulkCostRequirements),
        colors: @js($bulkColorOptions),
        color: '',
        common: '',
        commonCost: '',
        validPhysical(value) {
            return /^\d{1,14}$/.test(String(value));
        },
        validCost(value) {
            return /^(?:0*[1-9]\d{0,11})(?:\.\d{1,6})?$/.test(String(value));
        },
        scaled(value) {
            const match = String(value).match(/^(\d{1,14})(?:\.(\d{1,4}))?$/);
            if (!match) return null;
            return BigInt(match[1]) * 10000n + BigInt((match[2] || '').padEnd(4, '0'));
        },
        formatScaled(value) {
            const sign = value < 0n ? '-' : '';
            const absolute = value < 0n ? -value : value;
            const fraction = String(absolute % 10000n).padStart(4, '0').replace(/0+$/, '');
            return sign + String(absolute / 10000n) + (fraction ? '.' + fraction : '');
        },
        colorOption() {
            return this.colors.find(option => option.id === this.color) || {label: '', hex: null};
        },
        requiresCost(id, row) {
            if (!row.selected) return false;
            const increase = this.delta(row.physical_quantity, row.on_hand);
            return Boolean(this.costRequirements[String(id)]) && increase !== null && increase > 0n;
        },
        canApplyCost() {
            return Object.entries(this.entries).some(([id, row]) =>
                row.selected && String(row.color) === this.color && this.requiresCost(id, row)
            );
        },
        applyAll() {
            if (!this.validPhysical(this.common)) return;
            for (const row of Object.values(this.entries)) {
                if (row.selected && String(row.color) === this.color) row.physical_quantity = this.common;
            }
        },
        applyCostAll() {
            if (!this.validCost(this.commonCost)) return;
            for (const [id, row] of Object.entries(this.entries)) {
                if (row.selected && String(row.color) === this.color && this.requiresCost(id, row)) {
                    row.acquisition_unit_cost = this.commonCost;
                }
            }
        },
        delta(value, observed) {
            const physical = this.scaled(value);
            const current = this.scaled(observed);
            return physical === null || current === null ? null : physical - current;
        },
        difference(value, observed) {
            const delta = this.delta(value, observed);
            return delta === null ? '—' : (delta > 0n ? '+' : '') + this.formatScaled(delta);
        },
        differenceClass(value, observed) {
            const delta = this.delta(value, observed);
            return delta === null ? 'text-gray-500' : (delta > 0n ? 'text-success-600 dark:text-success-400' : (delta < 0n ? 'text-danger-600 dark:text-danger-400' : 'text-gray-500'));
        },
        totals() {
            let current = 0n, physical = 0n, difference = 0n;
            for (const row of Object.values(this.entries)) {
                if (!row.selected) continue;
                const onHand = this.scaled(row.on_hand);
                const counted = this.scaled(row.physical_quantity);
                if (onHand !== null) current += onHand;
                if (counted !== null) {
                    physical += counted;
                    if (onHand !== null) difference += counted - onHand;
                }
            }
            return {
                current: this.formatScaled(current),
                physical: this.formatScaled(physical),
                difference: (difference > 0n ? '+' : '') + this.formatScaled(difference),
                tone: difference > 0n ? 'positive' : (difference < 0n ? 'negative' : 'neutral')
            };
        }
    }"
    x-init="color = String(@js(array_key_first($bulkCatalog)))">
    <header class="fox-bulk-header">
        <div class="min-w-0">
            <p class="fox-smart-eyebrow">{{ __('inventory.bulk.heading') }}</p>
            <h2 class="fox-bulk-product-name">{{ $product->name }}</h2>
            <p class="fox-smart-help"><bdi>{{ $product->default_sku }}</bdi></p>
        </div>
        <div class="fox-bulk-location">
            <span class="fox-bulk-label">{{ __('inventory.bulk.location') }}</span>
            <strong>{{ $locationName }}</strong>
        </div>
    </header>

    <div class="fox-bulk-controls">
        <label class="fox-bulk-field">
            <span>{{ __('inventory.bulk.color') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input.select x-model="color" aria-label="{{ __('inventory.bulk.color') }}">
                    @foreach ($bulkColorOptions as $option)
                        <option value="{{ $option['id'] }}">{{ $option['label'] }}</option>
                    @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
        </label>
        <div class="fox-bulk-selected-color" aria-live="polite">
            <span class="fox-bulk-color-swatch" x-bind:style="colorOption().hex ? `background-color: ${colorOption().hex}` : ''" aria-hidden="true"></span>
            <span x-text="colorOption().label"></span>
        </div>
        <label class="fox-bulk-field">
            <span>{{ __('inventory.bulk.common_quantity') }}</span>
            <x-filament::input.wrapper>
                <x-filament::input type="number" min="0" max="99999999999999" step="1" inputmode="numeric"
                    x-model="common" x-bind:aria-invalid="common !== '' && !validPhysical(common)" />
            </x-filament::input.wrapper>
        </label>
        <x-filament::button type="button" color="gray" icon="heroicon-o-check"
            x-bind:disabled="!validPhysical(common)" x-on:click="applyAll()">
            {{ __('inventory.bulk.apply_all') }}
        </x-filament::button>

        @if (in_array(true, $bulkCostRequirements, true))
            <div class="fox-bulk-cost-controls" x-show="canApplyCost()" x-cloak>
                <label class="fox-bulk-field">
                    <span>{{ __('inventory.bulk.common_acquisition_cost') }}</span>
                    <x-filament::input.wrapper>
                        <x-filament::input type="number" min="0.000001" step="0.000001" inputmode="decimal"
                            x-model="commonCost" x-bind:aria-invalid="commonCost !== '' && !validCost(commonCost)" />
                    </x-filament::input.wrapper>
                </label>
                <x-filament::button type="button" color="gray" icon="heroicon-o-banknotes"
                    x-bind:disabled="!validCost(commonCost) || !canApplyCost()" x-on:click="applyCostAll()">
                    {{ __('inventory.bulk.apply_cost_all') }}
                </x-filament::button>
                <p class="fox-bulk-cost-help">{{ __('inventory.bulk.cost_required_explanation') }}</p>
            </div>
        @endif
    </div>

    <p class="fox-smart-help">{{ __('inventory.bulk.excluded_help') }}</p>
    <p class="fox-smart-help">{{ __('inventory.bulk.retained') }}</p>
    <p class="fox-smart-help" role="alert" x-show="common !== '' && !validPhysical(common)" x-cloak>{{ __('inventory.bulk.invalid_quantity') }}</p>
    <p class="fox-smart-help" role="alert" x-show="commonCost !== '' && !validCost(commonCost)" x-cloak>{{ __('inventory.bulk.invalid_cost') }}</p>
    @error('bulkEntries')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror

    @if ($bulkCatalog === [])
        <x-filament::empty-state :heading="__('inventory.bulk.no_variants')" />
    @else
        @php($hasCostRequirements = in_array(true, $bulkCostRequirements, true))
        @foreach ($bulkCatalog as $colorId => $group)
            <div x-show="color === '{{ $colorId }}'" x-cloak class="fox-bulk-variant-list">
                <div class="fox-inventory-scroll hidden md:block">
                    <table class="fox-smart-table fox-bulk-table">
                        <thead>
                            <tr>
                                <th class="fox-bulk-col-include">{{ __('inventory.bulk.include') }}</th>
                                <th>{{ __('inventory.bulk.size_sku') }}</th>
                                <th>{{ __('inventory.adjustments.ui.current_quantity') }}</th>
                                <th>{{ __('inventory.adjustments.ui.reserved_quantity') }}</th>
                                <th>{{ __('inventory.bulk.available') }}</th>
                                <th>{{ __('inventory.adjustments.ui.actual_quantity') }}</th>
                                <th>{{ __('inventory.bulk.difference') }}</th>
                                @if ($hasCostRequirements)
                                    <th>{{ __('inventory.adjustments.ui.acquisition_cost') }}</th>
                                @endif
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($group['variants'] as $id => $row)
                                @php($requiresAcquisitionCost = $bulkCostRequirements[$id] ?? false)
                                <tr wire:key="bulk-desktop-row-{{ $id }}">
                                    <td>
                                        @if ($row['registered'])
                                            <input type="checkbox" x-model="entries[{{ $id }}].selected"
                                                aria-label="{{ __('inventory.bulk.include') }} {{ $row['label'] }}">
                                        @else
                                            <span aria-hidden="true">—</span>
                                        @endif
                                    </td>
                                    <td>
                                        <strong>{{ $row['label'] }}</strong>
                                        <small><bdi>{{ $row['sku'] }}</bdi></small>
                                    </td>
                                    @foreach (['on_hand' => 'inventory.adjustments.ui.current_quantity', 'reserved' => 'inventory.adjustments.ui.reserved_quantity', 'available' => 'inventory.bulk.available'] as $field => $label)
                                        <td><span class="fox-bulk-quantity-label">{{ __($label) }}</span><bdi>{{ $row['registered'] ? \App\Models\QuantityFormatter::format((string) $row[$field]) : '—' }}</bdi></td>
                                    @endforeach
                                    @if ($row['registered'])
                                        <td>
                                            <x-filament::input.wrapper>
                                                <x-filament::input type="number" min="0" max="99999999999999" step="1" inputmode="numeric"
                                                    x-model="entries[{{ $id }}].physical_quantity" x-bind:disabled="!entries[{{ $id }}].selected"
                                                    x-bind:aria-invalid="entries[{{ $id }}].physical_quantity !== '' && !validPhysical(entries[{{ $id }}].physical_quantity)"
                                                    aria-label="{{ __('inventory.adjustments.ui.actual_quantity') }} {{ $row['label'] }}" />
                                            </x-filament::input.wrapper>
                                            @error('bulkEntries.'.$id.'.physical_quantity')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
                                        </td>
                                        <td>
                                            <bdi x-bind:class="differenceClass(entries[{{ $id }}].physical_quantity, @js($row['on_hand']))"
                                                x-text="entries[{{ $id }}].selected ? difference(entries[{{ $id }}].physical_quantity, @js($row['on_hand'])) : '—'"></bdi>
                                        </td>
                                        @if ($hasCostRequirements)
                                            <td>
                                                @if ($requiresAcquisitionCost)
                                                    <div x-show="requiresCost({{ $id }}, entries[{{ $id }}])" x-cloak>
                                                        <label class="fox-bulk-field">
                                                            <span>{{ __('inventory.adjustments.ui.acquisition_cost') }} <span class="fox-bulk-required" aria-hidden="true">*</span></span>
                                                        <x-filament::input.wrapper>
                                                            <x-filament::input type="number" min="0.000001" step="0.000001" inputmode="decimal"
                                                                x-model="entries[{{ $id }}].acquisition_unit_cost"
                                                                x-bind:disabled="!entries[{{ $id }}].selected || !requiresCost({{ $id }}, entries[{{ $id }}])"
                                                                aria-label="{{ __('inventory.adjustments.ui.acquisition_cost') }} {{ $row['label'] }}" />
                                                        </x-filament::input.wrapper>
                                                        </label>
                                                        @error('bulkEntries.'.$id.'.acquisition_unit_cost')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
                                                        <small>{{ __('inventory.bulk.cost_required') }}</small>
                                                    </div>
                                                @else
                                                    <span class="text-gray-500" aria-hidden="true">—</span>
                                                @endif
                                            </td>
                                        @endif
                                    @else
                                        <td colspan="{{ 2 + (int) $hasCostRequirements }}">
                                            <x-filament::badge color="warning">{{ __('inventory.bulk.unregistered') }}</x-filament::badge>
                                        </td>
                                    @endif
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <div class="fox-bulk-mobile-list md:hidden">
                    @foreach ($group['variants'] as $id => $row)
                        @php($requiresAcquisitionCost = $bulkCostRequirements[$id] ?? false)
                        <article wire:key="bulk-mobile-row-{{ $id }}" class="fox-bulk-mobile-card">
                            <div class="fox-bulk-mobile-heading">
                                @if ($row['registered'])
                                    <input type="checkbox" x-model="entries[{{ $id }}].selected"
                                        aria-label="{{ __('inventory.bulk.include') }} {{ $row['label'] }}">
                                @endif
                                <div class="min-w-0">
                                    <strong>{{ $row['label'] }}</strong>
                                    <small><bdi>{{ $row['sku'] }}</bdi></small>
                                </div>
                            </div>
                            @if ($row['registered'])
                                <dl class="fox-bulk-stock-metrics">
                                    @foreach (['on_hand' => 'inventory.adjustments.ui.current_quantity', 'reserved' => 'inventory.adjustments.ui.reserved_quantity', 'available' => 'inventory.bulk.available'] as $field => $label)
                                        <div><dt>{{ __($label) }}</dt><dd><bdi>{{ \App\Models\QuantityFormatter::format((string) $row[$field]) }}</bdi></dd></div>
                                    @endforeach
                                </dl>
                                <div class="fox-bulk-mobile-count">
                                    <label class="fox-bulk-field">
                                        <span>{{ __('inventory.adjustments.ui.actual_quantity') }}</span>
                                        <x-filament::input.wrapper>
                                            <x-filament::input type="number" min="0" max="99999999999999" step="1" inputmode="numeric"
                                                x-model="entries[{{ $id }}].physical_quantity" x-bind:disabled="!entries[{{ $id }}].selected"
                                                x-bind:aria-invalid="entries[{{ $id }}].physical_quantity !== '' && !validPhysical(entries[{{ $id }}].physical_quantity)"
                                                aria-label="{{ __('inventory.adjustments.ui.actual_quantity') }} {{ $row['label'] }}" />
                                        </x-filament::input.wrapper>
                                    </label>
                                    <div class="fox-bulk-difference">
                                        <span>{{ __('inventory.bulk.difference') }}</span>
                                        <strong><bdi x-bind:class="differenceClass(entries[{{ $id }}].physical_quantity, @js($row['on_hand']))"
                                            x-text="entries[{{ $id }}].selected ? difference(entries[{{ $id }}].physical_quantity, @js($row['on_hand'])) : '—'"></bdi></strong>
                                    </div>
                                </div>
                                @error('bulkEntries.'.$id.'.physical_quantity')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
                                @if ($requiresAcquisitionCost)
                                    <div x-show="requiresCost({{ $id }}, entries[{{ $id }}])" x-cloak class="fox-bulk-mobile-cost">
                                        <label class="fox-bulk-field">
                                            <span>{{ __('inventory.adjustments.ui.acquisition_cost') }} <span class="fox-bulk-required" aria-hidden="true">*</span></span>
                                            <x-filament::input.wrapper>
                                                <x-filament::input type="number" min="0.000001" step="0.000001" inputmode="decimal"
                                                    x-model="entries[{{ $id }}].acquisition_unit_cost"
                                                    x-bind:disabled="!entries[{{ $id }}].selected || !requiresCost({{ $id }}, entries[{{ $id }}])"
                                                    aria-label="{{ __('inventory.adjustments.ui.acquisition_cost') }} {{ $row['label'] }}" />
                                            </x-filament::input.wrapper>
                                        </label>
                                        @error('bulkEntries.'.$id.'.acquisition_unit_cost')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
                                        <p class="fox-bulk-cost-help">{{ __('inventory.bulk.cost_required') }}</p>
                                    </div>
                                @endif
                            @else
                                <x-filament::badge color="warning">{{ __('inventory.bulk.unregistered') }}</x-filament::badge>
                            @endif
                        </article>
                    @endforeach
                </div>
            </div>
        @endforeach
    @endif

    <section class="fox-bulk-summary" aria-live="polite" aria-label="{{ __('inventory.bulk.summary') }}">
        <article class="fox-inventory-kpi fox-inventory-tone-blue">
            <div><h3>{{ __('inventory.bulk.total_current') }}</h3><strong><bdi x-text="totals().current"></bdi></strong></div>
        </article>
        <article class="fox-inventory-kpi fox-inventory-tone-blue">
            <div><h3>{{ __('inventory.bulk.total_physical') }}</h3><strong><bdi x-text="totals().physical"></bdi></strong></div>
        </article>
        <article class="fox-inventory-kpi fox-inventory-tone-blue"
            x-bind:class="{'fox-bulk-positive': totals().tone === 'positive', 'fox-bulk-negative': totals().tone === 'negative'}">
            <div><h3>{{ __('inventory.bulk.total_difference') }}</h3><strong><bdi x-text="totals().difference"></bdi></strong></div>
        </article>
    </section>

    <p class="fox-bulk-cost-help">{{ __('inventory.bulk.cost_required_explanation') }}</p>
    <label class="fox-bulk-field fox-bulk-reason">
        <span>{{ __('inventory.adjustments.ui.reason') }} <span class="fox-bulk-required" aria-hidden="true">*</span></span>
        <x-filament::input.wrapper>
            <x-filament::input wire:model="bulkReason" maxlength="255" required
                aria-invalid="{{ $errors->has('bulkReason') ? 'true' : 'false' }}" />
        </x-filament::input.wrapper>
        @error('bulkReason')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
    </label>
    <label class="fox-bulk-field fox-bulk-notes">
        <span>{{ __('inventory.bulk.notes') }}</span>
        <x-filament::input.wrapper>
            <textarea wire:model="bulkNotes" maxlength="8000" class="fi-input w-full" rows="3"
                aria-invalid="{{ $errors->has('bulkNotes') ? 'true' : 'false' }}"></textarea>
        </x-filament::input.wrapper>
        @error('bulkNotes')<p class="fox-bulk-error" role="alert">{{ $message }}</p>@enderror
    </label>

    <div class="fox-bulk-footer">
        <x-filament::button color="gray" icon="heroicon-o-bookmark-square"
            wire:click="saveBulkAdjustment" wire:loading.attr="disabled"
            wire:target="saveBulkAdjustment,postBulkAdjustment,cancelBulkAdjustment">
            <span wire:loading.remove wire:target="saveBulkAdjustment">{{ __('inventory.adjustments.ui.save_draft') }}</span>
            <span wire:loading wire:target="saveBulkAdjustment">{{ __('inventory.bulk.saving') }}</span>
        </x-filament::button>
        <x-filament::button icon="heroicon-o-paper-airplane"
            wire:click="postBulkAdjustment" wire:loading.attr="disabled"
            wire:target="saveBulkAdjustment,postBulkAdjustment,cancelBulkAdjustment">
            <span wire:loading.remove wire:target="postBulkAdjustment">{{ __('inventory.adjustments.ui.post') }}</span>
            <span wire:loading wire:target="postBulkAdjustment">{{ __('inventory.bulk.preparing_post') }}</span>
        </x-filament::button>
        <x-filament::button color="gray" wire:click="cancelBulkAdjustment"
            wire:loading.attr="disabled" wire:target="saveBulkAdjustment,postBulkAdjustment,cancelBulkAdjustment">
            {{ __('inventory.bulk.cancel') }}
        </x-filament::button>
    </div>
</section>
