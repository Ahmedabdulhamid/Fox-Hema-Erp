<?php

namespace App\Modules\Treasury\Services;

use App\Filament\RequestDisplayData;
use App\Modules\AccessManagement\Models\Location;
use App\Modules\AccessManagement\Models\Module;
use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\POS\Models\PosSession;
use App\Modules\Treasury\Models\TreasuryAccount;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class TreasuryAccounts
{
    /** @var array<int, true> */
    private static array $writing = [];

    public function __construct(private readonly TreasuryAccess $access) {}

    public static function isWriting(int $id): bool
    {
        return isset(self::$writing[$id]);
    }

    /** @param array{name?: string, type?: string, ownership?: string, location_id?: ?int, currency?: string, is_active?: bool, bank_name?: ?string, account_identifier?: ?string} $data */
    public function save(User $actor, array $data, ?TreasuryAccount $account = null): TreasuryAccount
    {
        return DB::transaction(function () use ($actor, $data, $account): TreasuryAccount {
            ModuleRegistryLock::acquire();
            abort_unless(Module::where('code', 'access_management')->exists(), 403);
            $account = $account === null ? null : TreasuryAccount::whereKey($account->id)->lockForUpdate()->firstOrFail();
            $before = $account?->only(['name', 'is_active', 'bank_name', 'account_identifier']);
            $allowed = $account === null
                ? ['name', 'type', 'ownership', 'location_id', 'currency', 'is_active', 'bank_name', 'account_identifier']
                : ['name', 'is_active', 'bank_name', 'account_identifier'];
            if (array_diff(array_keys($data), $allowed) !== []) {
                throw ValidationException::withMessages(['account' => __('treasury.validation.account_fields_unsupported')]);
            }
            $values = array_replace($account?->only(['name', 'type', 'ownership', 'location_id', 'currency', 'is_active', 'bank_name', 'account_identifier'])
                ?? ['currency' => 'EGP', 'location_id' => null, 'is_active' => true, 'bank_name' => null, 'account_identifier' => null], $data);
            Validator::make($values, [
                'name' => ['required', 'string', 'max:191'],
                'type' => ['required', Rule::in(['branch_cashbox', 'central_cashbox', 'location_cashbox', 'bank', 'provider_settlement'])],
                'ownership' => ['required', Rule::in(['location', 'central'])],
                'location_id' => ['nullable', 'integer'],
                'currency' => ['required', Rule::in(['EGP'])], 'is_active' => ['required', 'boolean'],
                'bank_name' => ['nullable', 'string', 'max:120'], 'account_identifier' => ['nullable', 'string', 'max:120'],
            ])->validate();
            if (array_key_exists('name', $data)) {
                $values['name'] = trim($values['name']);
            }
            $locationId = $values['location_id'] === null ? null : (int) $values['location_id'];
            $values['location_id'] = $locationId;
            if (($values['ownership'] === 'central') !== ($locationId === null)
                || ($values['type'] === 'central_cashbox' && $values['ownership'] !== 'central')
                || (in_array($values['type'], ['branch_cashbox', 'location_cashbox', 'provider_settlement'], true) && $locationId === null)
                || ($values['type'] !== 'bank' && ($values['bank_name'] !== null || $values['account_identifier'] !== null))) {
                throw ValidationException::withMessages(['ownership' => __('treasury.validation.account_ownership_invalid')]);
            }
            $this->access->operation($actor, $values['type'] === 'bank' || $values['type'] === 'provider_settlement'
                ? TreasuryPermissions::MANAGE_BANKS : TreasuryPermissions::MANAGE_CASHBOXES, $locationId);
            if ($account !== null && ! $values['is_active'] && PosSession::query()
                ->where('cash_treasury_account_id', $account->id)
                ->whereIn('status', ['open', 'closing'])
                ->lockForUpdate()->first() !== null) {
                throw ValidationException::withMessages(['is_active' => __('pos.validation.drawer_has_active_shift')]);
            }
            if ($locationId !== null) {
                $location = Location::whereKey($locationId)->lockForUpdate()->firstOrFail();
                if (! $location->is_active || ($values['type'] === 'branch_cashbox' && $location->type !== 'branch')) {
                    throw ValidationException::withMessages(['location_id' => __('treasury.validation.active_branch_required')]);
                }
            }
            $sameScopeName = TreasuryAccount::query()
                ->where('ownership', $values['ownership'])
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($values['name']))]);
            if ($locationId === null) {
                $sameScopeName->whereNull('location_id');
            } else {
                $sameScopeName->where('location_id', $locationId);
            }
            if ($account !== null) {
                $sameScopeName->where('id', '!=', $account->id);
            }
            if ($sameScopeName->exists()) {
                throw ValidationException::withMessages(['name' => __('treasury.validation.duplicate_account_name')]);
            }
            if ($account === null) {
                $account = TreasuryAccount::create($values + ['created_by' => $actor->id, 'updated_by' => $actor->id]);
            } else {
                self::$writing[$account->id] = true;
                try {
                    $account->fill($values + ['updated_by' => $actor->id])->save();
                } finally {
                    unset(self::$writing[$account->id]);
                }
            }
            app(AuditLogger::class)->record('treasury_account_saved', metadata: [
                'account_id' => $account->id, 'ownership' => $account->ownership, 'location_id' => $locationId,
                'is_active' => $account->is_active, 'changes' => array_keys($data),
                'before' => $before, 'after' => $account->only(['name', 'is_active', 'bank_name', 'account_identifier']),
            ], actor: $actor);

            return $account->refresh();
        }, 3);
    }

    public function visible(User $actor): Collection
    {
        $query = $this->access->scope(TreasuryAccount::query(), $actor)->orderBy('code');

        return RequestDisplayData::remember('treasury.visible-accounts:'.json_encode([$query->toSql(), $query->getBindings()], JSON_THROW_ON_ERROR),
            fn (): Collection => $query->get());
    }
}
