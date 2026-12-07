<?php

namespace App\Filament\Pages;

use BackedEnum;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

abstract class PremiumViewRecord extends ViewRecord
{
    protected ?ActionGroup $groupedHeaderActions = null;

    public function getCachedHeaderActions(): array
    {
        $actions = parent::getCachedHeaderActions();

        if (count($actions) <= 1) {
            return $actions;
        }

        $this->groupedHeaderActions ??= ActionGroup::make($actions)
            ->label(__('More actions'))
            ->button()
            ->icon('heroicon-m-ellipsis-vertical')
            ->color('gray')
            ->size('sm')
            ->tooltip(__('More actions'))
            ->dropdownPlacement('bottom-end')
            ->livewire($this);

        return [$this->groupedHeaderActions];
    }

    public function getHeading(): string|Htmlable|null
    {
        return view('filament.components.record-heading', [
            'icon' => $this->getRecordHeaderIcon(),
            'resourceLabel' => static::getResource()::getModelLabel(),
            'title' => $this->resolveRecordTitle($this->getRecord()),
        ]);
    }

    public function getSubheading(): string|Htmlable|null
    {
        $record = $this->getRecord();
        $attributes = $record->getAttributes();
        $reference = $this->resolveRecordReference($record, $attributes);
        $status = $this->resolveRecordStatus($record, $attributes);
        $updatedAt = $record->getAttribute('updated_at');

        return view('filament.components.record-meta', [
            'reference' => $reference,
            'status' => $status,
            'updatedAt' => $updatedAt instanceof Carbon
                ? $updatedAt->locale(app()->getLocale())->isoFormat('ll · LT')
                : null,
        ]);
    }

    /** @return array<string> */
    public function getPageClasses(): array
    {
        return [
            ...parent::getPageClasses(),
            'fox-premium-record-page',
            'fox-record-'.$this->getRecordCategory(),
        ];
    }

    /** @param array<string, mixed> $attributes */
    private function resolveRecordReference(Model $record, array $attributes): ?string
    {
        foreach (['code', 'number', 'reference_number', 'reference', 'default_sku', 'sku'] as $attribute) {
            if (! array_key_exists($attribute, $attributes)) {
                continue;
            }

            $value = $record->getAttribute($attribute);
            if (filled($value)) {
                return (string) $value;
            }
        }

        return null;
    }

    private function resolveRecordTitle(Model $record): string
    {
        foreach (['name', 'display_name', 'title', 'code', 'number', 'reference_number', 'reference', 'default_sku', 'sku'] as $attribute) {
            $value = $record->getAttribute($attribute);
            if (filled($value)) {
                return (string) $value;
            }
        }

        foreach ($record->getAttributes() as $attribute => $value) {
            if (str_ends_with($attribute, '_number') && filled($value)) {
                return (string) $value;
            }
        }

        if (filled($record->getAttribute('display_reference'))) {
            return (string) $record->getAttribute('display_reference');
        }

        return __('admin_ui.record');
    }

    /** @param array<string, mixed> $attributes @return array{label: string, tone: string}|null */
    private function resolveRecordStatus(Model $record, array $attributes): ?array
    {
        if (array_key_exists('status', $attributes)) {
            $status = $record->getAttribute('status');
            $value = $status instanceof BackedEnum ? $status->value : ($status instanceof UnitEnum ? $status->name : $status);
            $label = is_object($status) && method_exists($status, 'getLabel')
                ? $status->getLabel()
                : __(str((string) $value)->replace('_', ' ')->title()->toString());

            return ['label' => (string) $label, 'tone' => $this->statusTone((string) $value)];
        }

        if (array_key_exists('is_active', $attributes)) {
            $isActive = (bool) $record->getAttribute('is_active');

            return [
                'label' => __($isActive ? 'admin_ui.active' : 'admin_ui.inactive'),
                'tone' => $isActive ? 'success' : 'neutral',
            ];
        }

        return null;
    }

    private function statusTone(string $status): string
    {
        return match (strtolower($status)) {
            'active', 'approved', 'confirmed', 'fulfilled', 'paid', 'posted', 'received', 'success' => 'success',
            'cancelled', 'failed', 'inactive', 'out_of_stock', 'rejected', 'reversed', 'void' => 'danger',
            'draft', 'partially_fulfilled', 'partially_paid', 'partially_received', 'pending', 'pending_inspection' => 'warning',
            default => 'neutral',
        };
    }

    private function getRecordCategory(): string
    {
        $resource = strtolower(static::getResource());

        return match (true) {
            str_contains($resource, 'product') => 'product',
            str_contains($resource, 'customer'), str_contains($resource, 'supplier'), str_contains($resource, 'user') => 'party',
            str_contains($resource, 'invoice'), str_contains($resource, 'order'), str_contains($resource, 'bill'),
            str_contains($resource, 'payment'), str_contains($resource, 'refund'), str_contains($resource, 'receipt'),
            str_contains($resource, 'creditnote'), str_contains($resource, 'return') => 'transaction',
            str_contains($resource, 'treasury') => 'treasury',
            str_contains($resource, 'inventory'), str_contains($resource, 'stock'), str_contains($resource, 'allocation') => 'inventory',
            default => 'configuration',
        };
    }

    private function getRecordHeaderIcon(): string
    {
        return match ($this->getRecordCategory()) {
            'product' => 'package',
            'party' => 'contact-round',
            'transaction' => 'receipt-text',
            'treasury' => 'wallet-cards',
            'inventory' => 'boxes',
            default => 'settings-2',
        };
    }
}
