<?php

namespace App\Modules\Purchasing\Filament;

use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Services\PurchasingAccess;
use App\Modules\Purchasing\Services\PurchasingPermissions;
use App\Modules\Purchasing\Services\SupplierService;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

final class SupplierLifecycleActions
{
    /** @return list<Action> */
    public static function rowActions(): array
    {
        return [
            Action::make('archive')->label(__('supplier_lifecycle.archive'))->icon('heroicon-o-archive-box')->color('warning')
                ->authorize('archive')->visible(fn (Supplier $record): bool => $record->is_active)
                ->requiresConfirmation()->modalHeading(__('supplier_lifecycle.archive_heading'))
                ->modalDescription(__('supplier_lifecycle.archive_description'))
                ->action(fn (Supplier $record, Component $livewire) => self::changeStatus($record, $livewire, false)),
            Action::make('reactivate')->label(__('supplier_lifecycle.reactivate'))->icon('heroicon-o-arrow-path')->color('success')
                ->authorize('reactivate')->visible(fn (Supplier $record): bool => ! $record->is_active)
                ->requiresConfirmation()->modalHeading(__('supplier_lifecycle.reactivate_heading'))
                ->action(fn (Supplier $record, Component $livewire) => self::changeStatus($record, $livewire, true)),
            Action::make('permanentDelete')->label(__('supplier_lifecycle.delete'))->icon('heroicon-o-trash')->color('danger')
                ->authorize('delete')->requiresConfirmation(fn (Supplier $record): bool => app(SupplierService::class)->deletionBlockers($record) === [])
                ->modalHeading(__('supplier_lifecycle.delete_heading'))
                ->modalDescription(__('supplier_lifecycle.delete_description'))
                ->action(fn (Supplier $record) => self::run(
                    fn () => app(SupplierService::class)->delete(auth()->user(), $record),
                    'supplier_lifecycle.deleted',
                    'supplier_lifecycle.delete_blocked',
                )),
        ];
    }

    /** @return list<BulkAction> */
    public static function bulkActions(): array
    {
        return [
            self::bulk('archiveSelected', 'archive', 'archive', PurchasingPermissions::DEACTIVATE, 'warning'),
            self::bulk('reactivateSelected', 'reactivate', 'reactivate', PurchasingPermissions::DEACTIVATE, 'success'),
            self::bulk('deleteSelected', 'delete', 'delete', PurchasingPermissions::DELETE, 'danger'),
        ];
    }

    private static function bulk(string $name, string $label, string $operation, string $permission, string $color): BulkAction
    {
        return BulkAction::make($name)->label(__('supplier_lifecycle.bulk.'.$label))->color($color)
            ->visible(fn (): bool => app(PurchasingAccess::class)->allows(auth()->user(), PurchasingPermissions::VIEW)
                && app(PurchasingAccess::class)->allows(auth()->user(), $permission))
            ->requiresConfirmation()
            ->modalDescription($operation === 'archive' ? __('supplier_lifecycle.archive_description') : null)
            ->action(function (Collection $records) use ($operation): void {
                if ($operation === 'delete') {
                    $result = app(SupplierService::class)->deleteMany(auth()->user(), $records->modelKeys());
                    $blocked = array_values($result['blocked']);
                    Notification::make()
                        ->title(__('supplier_lifecycle.bulk.result', ['successful' => $result['successful'], 'blocked' => count($blocked)]))
                        ->body($blocked === [] ? null : __('supplier_lifecycle.bulk.blocked_guidance'))
                        ->color($blocked !== [] ? 'warning' : 'success')->send();

                    return;
                }

                $successful = $operation === 'archive'
                    ? app(SupplierService::class)->archiveMany(auth()->user(), $records->modelKeys())
                    : app(SupplierService::class)->reactivateMany(auth()->user(), $records->modelKeys());
                Notification::make()
                    ->title(__('supplier_lifecycle.bulk.result', ['successful' => $successful, 'blocked' => 0]))
                    ->success()->send();
            })->deselectRecordsAfterCompletion();
    }

    private static function run(callable $operation, string $successMessage, string $failureMessage): mixed
    {
        try {
            $result = $operation();
            Notification::make()->title(__($successMessage))->success()->send();

            return $result;
        } catch (ValidationException $exception) {
            Notification::make()->title(__($failureMessage))
                ->body(collect($exception->errors())->flatten()->implode(' '))->danger()->send();

            return null;
        }
    }

    private static function changeStatus(Supplier $record, Component $livewire, bool $active): void
    {
        $updated = self::run(
            fn () => $active
                ? app(SupplierService::class)->reactivate(auth()->user(), $record)
                : app(SupplierService::class)->archive(auth()->user(), $record),
            $active ? 'supplier_lifecycle.reactivated' : 'supplier_lifecycle.archived',
            $active ? 'supplier_lifecycle.reactivate_blocked' : 'supplier_lifecycle.archive_blocked',
        );
        if ($updated instanceof Supplier) {
            $record->is_active = $updated->is_active;
            if ($livewire instanceof EditRecord) {
                $livewire->refreshFormData(['is_active']);
            }
        }
    }
}
