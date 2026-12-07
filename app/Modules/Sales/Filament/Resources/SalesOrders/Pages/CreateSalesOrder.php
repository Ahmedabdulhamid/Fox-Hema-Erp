<?php

namespace App\Modules\Sales\Filament\Resources\SalesOrders\Pages;

use App\Filament\ActionMenu;
use App\Modules\Sales\Filament\ReportsSalesValidationErrors;
use App\Modules\Sales\Filament\Resources\SalesOrders\SalesOrderResource;
use App\Modules\Sales\Filament\SalesMutation;
use App\Modules\Sales\Services\SalesOrderService;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

class CreateSalesOrder extends CreateRecord
{
    use ReportsSalesValidationErrors;

    protected static string $resource = SalesOrderResource::class;

    protected static bool $canCreateAnother = false;

    #[Locked]
    public string $submissionId;

    public function mount(): void
    {
        $this->submissionId = (string) Str::uuid7();
        parent::mount();
    }

    protected function handleRecordCreation(array $data): Model
    {
        return SalesMutation::run(fn () => app(SalesOrderService::class)->create(auth()->user(), $data, $this->submissionId), 'data');
    }

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label(__('Save draft'));
    }

    protected function getRedirectUrl(): string
    {
        return SalesOrderResource::getUrl('view', ['record' => $this->record]);
    }

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([Action::make('saveDraft')->label(__('Save draft'))->icon('heroicon-o-document-arrow-down')->action('create'),
            Action::make('back')->label(__('Cancel'))->color('gray')->icon('heroicon-o-x-mark')->url(SalesOrderResource::getUrl('index'))])];
    }

    protected function getFormActions(): array
    {
        return [];
    }
}
