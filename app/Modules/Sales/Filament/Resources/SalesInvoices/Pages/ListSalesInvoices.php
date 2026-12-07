<?php

namespace App\Modules\Sales\Filament\Resources\SalesInvoices\Pages;

use App\Filament\ActionMenu;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\Sales\Filament\ReportsSalesValidationErrors;
use App\Modules\Sales\Filament\Resources\SalesInvoices\SalesInvoiceResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\DB;

class ListSalesInvoices extends ListRecords
{
    use ReportsSalesValidationErrors;

    protected static string $resource = SalesInvoiceResource::class;

    protected function getHeaderActions(): array
    {
        return [ActionMenu::forHeader([
            CreateAction::make(),
            Action::make('configureInvoiceSequence')
                ->label(__('invoices.configure_sequence'))
                ->visible(fn (): bool => auth()->user()?->isGlobalSuperAdmin() === true)
                ->schema([
                    TextInput::make('next_number')
                        ->label(__('invoices.next_sequence_number'))
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(999999999999)
                        ->required()
                        ->default(fn (): int => ((int) DB::table('document_number_sequences')->where('global_scope', 'INV')->value('last_number')) + 1),
                ])
                ->action(function (array $data): void {
                    $actor = auth()->user();
                    abort_unless($actor instanceof User, 403);
                    DB::transaction(
                        fn () => app(DocumentNumberService::class)->configureInitialInvoiceNumber($actor, (int) $data['next_number']),
                        3,
                    );
                    Notification::make()->title(__('invoices.sequence_configured'))->success()->send();
                }),
        ])];
    }
}
