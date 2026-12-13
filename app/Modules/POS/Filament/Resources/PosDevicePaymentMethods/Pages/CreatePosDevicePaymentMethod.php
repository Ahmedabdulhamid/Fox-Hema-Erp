<?php

namespace App\Modules\POS\Filament\Resources\PosDevicePaymentMethods\Pages;

use App\Modules\POS\Filament\Resources\PosDevicePaymentMethods\PosDevicePaymentMethodResource;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Services\PosDeviceManagement;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class CreatePosDevicePaymentMethod extends CreateRecord
{
    protected static string $resource = PosDevicePaymentMethodResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PosDeviceManagement::class)->configurePaymentMethods(
                auth()->user(),
                PosDevice::findOrFail($data['pos_device_id']),
                $data['payment_methods'] ?? [],
                preserveExisting: true,
            );
        } catch (ValidationException $exception) {
            Notification::make()
                ->title(__('pos.notifications.payment_configuration_failed'))
                ->body(collect($exception->errors())->flatten()->implode(' '))
                ->danger()
                ->send();

            throw $exception;
        }
    }
}
