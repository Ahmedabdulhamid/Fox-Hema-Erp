<?php

namespace App\Modules\Treasury\Filament\Resources\TreasuryOperations\Pages;

use App\Filament\Pages\PremiumViewRecord as ViewRecord;
use App\Models\MoneyFormatter;
use App\Modules\Treasury\Filament\Resources\TreasuryOperations\TreasuryOperationResource;
use App\Modules\Treasury\Filament\TreasuryMutation;
use App\Modules\Treasury\Services\TreasuryService;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ViewTreasuryOperation extends ViewRecord
{
    protected static string $resource = TreasuryOperationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('post')->label(__('treasury.actions.post'))->authorize('post')->requiresConfirmation()
                ->modalHeading(__('treasury.modals.post_heading'))
                ->modalDescription(fn (): string => __('treasury.modals.post_description').' '.MoneyFormatter::format($this->record->amount))
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel(__('treasury.actions.confirm_post'))
                ->modalCancelActionLabel(__('treasury.actions.cancel'))
                ->stickyModalFooter()
                ->schema(fn (): array => $this->shiftSelectionFields())
                ->action(fn (Action $action, array $data) => $this->mutate(
                    $action,
                    fn () => app(TreasuryService::class)->post(auth()->user(), $this->record, $this->shiftSelections($data)),
                )),
            Action::make('cancel')->label(__('treasury.actions.cancel_draft'))->authorize('cancel')->requiresConfirmation()
                ->modalHeading(__('treasury.modals.cancel_heading'))
                ->modalDescription(__('treasury.modals.cancel_description'))
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel(__('treasury.actions.confirm_cancel'))
                ->modalCancelActionLabel(__('treasury.actions.keep_draft'))
                ->stickyModalFooter()
                ->schema([
                    Hidden::make('operation_key')->default(fn (): string => (string) Str::uuid7())->required(),
                    Textarea::make('reason')->label(__('Reason'))->required()->maxLength(16000),
                ])->action(fn (Action $action, array $data) => $this->mutate(
                    $action,
                    fn () => app(TreasuryService::class)->cancel(auth()->user(), $this->record, $data['operation_key'], $data['reason']),
                )),
            Action::make('reverse')->label(__('treasury.actions.reverse'))->authorize('reverse')->requiresConfirmation()
                ->modalHeading(__('treasury.modals.reverse_heading'))
                ->modalDescription(__('treasury.modals.reverse_description'))
                ->modalWidth(Width::Medium)
                ->modalSubmitActionLabel(__('treasury.actions.confirm_reverse'))
                ->modalCancelActionLabel(__('treasury.actions.cancel'))
                ->stickyModalFooter()
                ->schema(fn (): array => [
                    Hidden::make('operation_key')->default(fn (): string => (string) Str::uuid7())->required(),
                    Textarea::make('reason')->label(__('Reason'))->required()->maxLength(16000),
                    ...$this->shiftSelectionFields(reversal: true),
                ])->action(fn (Action $action, array $data) => $this->mutate(
                    $action,
                    fn () => app(TreasuryService::class)->reverse(
                        auth()->user(),
                        $this->record,
                        $data['operation_key'],
                        $data['reason'],
                        $this->shiftSelections($data),
                    ),
                )),
        ];
    }

    /** @return list<Select> */
    private function shiftSelectionFields(bool $reversal = false): array
    {
        $options = app(TreasuryService::class)->shiftSelectionOptions(auth()->user(), $this->record, $reversal);
        $fields = [];
        foreach ($options as $name => $sessions) {
            $fields[] = Select::make($name)
                ->label(__($name === 'source_shift_id' ? 'treasury.fields.source_pos_shift' : 'treasury.fields.destination_pos_shift'))
                ->options($sessions)
                ->required()
                ->native(false);
        }

        return $fields;
    }

    /** @param array<string, mixed> $data @return array{account_id?: int|string, destination_account_id?: int|string} */
    private function shiftSelections(array $data): array
    {
        $selections = [];
        foreach (['source_shift_id' => 'account_id', 'destination_shift_id' => 'destination_account_id'] as $field => $accountField) {
            if (filled($data[$field] ?? null)) {
                $selections[$accountField] = $data[$field];
            }
        }

        return $selections;
    }

    private function mutate(Action $action, \Closure $operation): void
    {
        try {
            TreasuryMutation::run($operation);
        } catch (ValidationException) {
            $action->halt();
        }
        Notification::make()->title(__('treasury.notifications.operation_completed'))->success()->send();
        $this->redirect(TreasuryOperationResource::getUrl('view', ['record' => $this->record]));
    }
}
