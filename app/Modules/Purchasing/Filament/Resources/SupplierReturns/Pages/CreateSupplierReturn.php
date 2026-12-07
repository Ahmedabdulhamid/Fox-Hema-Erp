<?php

namespace App\Modules\Purchasing\Filament\Resources\SupplierReturns\Pages;

use App\Modules\Purchasing\Filament\Resources\SupplierReturns\SupplierReturnResource;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Services\SupplierReturnService;
use Brick\Math\BigDecimal;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class CreateSupplierReturn extends CreateRecord
{
    protected static string $resource = SupplierReturnResource::class;

    protected static bool $canCreateAnother = false;

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(__('supplier_returns.confirm'))->icon('heroicon-o-check');
    }

    public function mount(): void
    {
        parent::mount();
        $receiptUuid = request()->query('receipt');
        if (! is_string($receiptUuid) || $receiptUuid === '') {
            return;
        }
        $receipt = PurchaseReceipt::where('uuid', $receiptUuid)->where('status', 'posted')->with('purchaseOrder:id,supplier_id')->first();
        if ($receipt === null) {
            return;
        }
        $rows = app(SupplierReturnService::class)->eligibleVariants((int) $receipt->purchaseOrder->supplier_id, (int) $receipt->location_id);
        $this->form->fill([
            'idempotency_key' => (string) Str::uuid7(), 'supplier_id' => $receipt->purchaseOrder->supplier_id,
            'location_id' => $receipt->location_id, 'product_ids' => $rows->pluck('product_id')->unique()->values()->all(), 'reason' => '',
            'items' => $rows->map(fn (object $row): array => ['variant_id' => $row->variant_id, 'product_id' => $row->product_id, 'product' => $row->product_name,
                'color' => $row->color_name ?: __('supplier_returns.no_color'), 'color_hex' => $row->color_hex, 'size' => $row->size_name ?: __('supplier_returns.no_size'),
                'on_hand' => $row->on_hand, 'reserved' => $row->reserved, 'available' => $row->available, 'maximum' => $row->maximum,
                'unit_value' => (string) BigDecimal::of($row->unit_value ?? 0)->toScale(4), 'quantity' => null])->all(),
        ]);
    }

    protected function handleRecordCreation(array $data): Model
    {
        $data['items'] = collect($data['items'] ?? [])->filter(fn (array $row): bool => BigDecimal::of($row['quantity'] ?? 0)->isPositive())
            ->map(fn (array $row): array => ['variant_id' => (int) $row['variant_id'], 'quantity' => (string) $row['quantity']])->values()->all();
        if ($data['items'] === []) {
            throw ValidationException::withMessages(['data.items' => __('supplier_returns.select_one')]);
        }

        try {
            return app(SupplierReturnService::class)->postForSupplier(auth()->user(), $data);
        } catch (ValidationException $exception) {
            Notification::make()->danger()->title(__('supplier_returns.failed'))->body(collect($exception->errors())->flatten()->implode(' '))->send();

            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()->danger()->title(__('supplier_returns.failed'))->body(__('supplier_returns.try_again'))->send();

            throw $exception;
        }
    }

    protected function getRedirectUrl(): string
    {
        return SupplierReturnResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()->success()->title(__('supplier_returns.posted'));
    }
}
