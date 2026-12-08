<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\AccessManagement\Services\AuditLogger;
use App\Modules\AccessManagement\Services\ModuleRegistryLock;
use App\Modules\Purchasing\Models\Supplier;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SupplierService
{
    public function __construct(
        private readonly PurchasingAccess $access,
        private readonly SupplierReferenceChecker $references,
    ) {}

    public function create(User $actor, array $data): Supplier
    {
        return $this->save($actor, $data);
    }

    public function update(User $actor, Supplier $supplier, array $data): Supplier
    {
        abort_unless($supplier->exists, 404);

        return $this->save($actor, $data, $supplier);
    }

    public function activate(User $actor, Supplier $supplier): Supplier
    {
        return $this->reactivate($actor, $supplier);
    }

    public function deactivate(User $actor, Supplier $supplier): Supplier
    {
        return $this->archive($actor, $supplier);
    }

    public function archive(User $actor, Supplier $supplier): Supplier
    {
        return $this->setActive($actor, $supplier, false);
    }

    public function reactivate(User $actor, Supplier $supplier): Supplier
    {
        return $this->setActive($actor, $supplier, true);
    }

    public function archiveMany(User $actor, array $supplierIds): int
    {
        return $this->setActiveMany($actor, $supplierIds, false);
    }

    public function reactivateMany(User $actor, array $supplierIds): int
    {
        return $this->setActiveMany($actor, $supplierIds, true);
    }

    public function delete(User $actor, Supplier $supplier): void
    {
        $result = $this->deleteMany($actor, [$supplier->id]);
        if (isset($result['blocked'][$supplier->id])) {
            throw ValidationException::withMessages(['supplier' => $result['blocked'][$supplier->id]]);
        }
    }

    /** @return list<string> */
    public function deletionBlockers(Supplier $supplier): array
    {
        $supplier = Supplier::query()->findOrFail($supplier->id);
        $references = $this->references->referencesFor([$supplier->id])[$supplier->id] ?? [];

        return $references === [] ? [] : [$this->references->deletionReason($references, $supplier->is_active)];
    }

    /**
     * @param  list<int>  $supplierIds
     * @return array{successful: int, blocked: array<int, string>}
     */
    public function deleteMany(User $actor, array $supplierIds): array
    {
        $supplierIds = $this->normalizeSupplierIds($supplierIds);
        if ($supplierIds === []) {
            return ['successful' => 0, 'blocked' => []];
        }

        return DB::transaction(function () use ($actor, $supplierIds): array {
            ModuleRegistryLock::acquire();
            $this->access->authorize($actor, PurchasingPermissions::VIEW);
            $this->access->authorize($actor, PurchasingPermissions::DELETE);
            $suppliers = Supplier::whereKey($supplierIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($suppliers->count() === count($supplierIds), 404);
            $references = $this->references->referencesFor($supplierIds);
            $blocked = [];
            $successful = 0;

            foreach ($suppliers as $supplier) {
                $supplierReferences = $references[$supplier->id] ?? [];
                if ($supplierReferences !== []) {
                    $blocked[$supplier->id] = $supplier->name.': '.$this->references->deletionReason($supplierReferences, $supplier->is_active);

                    continue;
                }

                try {
                    $supplier->delete();
                } catch (QueryException $exception) {
                    $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
                    if (! in_array($sqlState, ['23000', '23503'], true)) {
                        throw $exception;
                    }
                    $blocked[$supplier->id] = $supplier->name.': '.__(
                        'supplier_lifecycle.delete_blocked_database',
                        [
                            'archived' => $supplier->is_active ? '' : ' '.__('supplier_lifecycle.already_archived'),
                            'alternative' => $supplier->is_active ? ' '.__('supplier_lifecycle.archive_alternative') : '',
                        ],
                    );

                    continue;
                }

                app(AuditLogger::class)->record('supplier_permanently_deleted', actor: $actor,
                    metadata: ['supplier_id' => $supplier->id, 'supplier_uuid' => $supplier->uuid]);
                $successful++;
            }

            return ['successful' => $successful, 'blocked' => $blocked];
        }, 3);
    }

    /** Shared master data; historical relationships deliberately include inactive suppliers. */
    public function activeOptions(User $actor): array
    {
        $this->access->authorize($actor, PurchasingPermissions::VIEW);

        return Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id')->all();
    }

    private function save(User $actor, array $data, ?Supplier $supplier = null): Supplier
    {
        try {
            return DB::transaction(function () use ($actor, $data, $supplier): Supplier {
                ModuleRegistryLock::acquire();
                $this->access->authorize($actor, PurchasingPermissions::VIEW);
                $this->access->authorize($actor, $supplier === null ? PurchasingPermissions::CREATE : PurchasingPermissions::UPDATE);
                if (array_key_exists('is_active', $data)) {
                    throw ValidationException::withMessages(['is_active' => __('supplier_lifecycle.status_change_action')]);
                }
                $supplier = $supplier === null ? new Supplier : Supplier::whereKey($supplier->id)->lockForUpdate()->firstOrFail();
                $values = array_replace(['payment_terms_days' => 0], $supplier->getAttributes(), $data);
                foreach (['code', 'name', 'contact', 'phone', 'email', 'tax_number'] as $field) {
                    if (isset($values[$field]) && is_string($values[$field])) {
                        $values[$field] = trim($values[$field]);
                    }
                }
                $rules = [
                    'code' => ['required', 'string', 'max:50', Rule::unique('suppliers', 'code')->ignore($supplier)],
                    'name' => ['required', 'string', 'max:255'],
                    'contact' => ['nullable', 'string', 'max:255'],
                    'phone' => ['nullable', 'string', 'max:30'],
                    'email' => ['nullable', 'string', 'email', 'max:255'],
                    'address' => ['nullable', 'string', $this->textLimit('address')],
                    'tax_number' => ['nullable', 'string', 'max:100'],
                    'payment_terms_days' => ['required', 'integer', 'min:0', 'max:65535'],
                    'notes' => ['nullable', 'string', $this->textLimit('notes')],
                ];
                $validated = Validator::make(Arr::only($values, array_keys($rules)), $rules)->validate();
                $supplier->fill($validated);
                if (! $supplier->exists) {
                    $supplier->is_active = true;
                }
                $supplier->save();

                return $supplier;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (isset($data['code']) && Supplier::where('code', trim((string) $data['code']))
                ->when($supplier !== null, fn ($query) => $query->whereKeyNot($supplier->id))->exists()) {
                throw ValidationException::withMessages(['code' => __('validation.unique', ['attribute' => __('Supplier code')])]);
            }
            throw $exception;
        }
    }

    private function textLimit(string $field): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($field): void {
            if (is_string($value) && strlen($value) > 65535) {
                $fail(__($field === 'address' ? 'The address must not exceed 65535 bytes.' : 'The notes must not exceed 65535 bytes.'));
            }
        };
    }

    private function setActive(User $actor, Supplier $supplier, bool $active): Supplier
    {
        abort_unless($supplier->exists, 404);

        $this->setActiveMany($actor, [$supplier->id], $active);

        return $supplier->refresh();
    }

    /** @param list<int> $supplierIds */
    private function setActiveMany(User $actor, array $supplierIds, bool $active): int
    {
        $supplierIds = $this->normalizeSupplierIds($supplierIds);
        if ($supplierIds === []) {
            return 0;
        }

        return DB::transaction(function () use ($actor, $supplierIds, $active): int {
            ModuleRegistryLock::acquire();
            $this->access->authorize($actor, PurchasingPermissions::VIEW);
            $this->access->authorize($actor, PurchasingPermissions::DEACTIVATE);
            $suppliers = Supplier::whereKey($supplierIds)->orderBy('id')->lockForUpdate()->get();
            abort_unless($suppliers->count() === count($supplierIds), 404);
            foreach ($suppliers as $supplier) {
                if ($supplier->is_active === $active) {
                    continue;
                }

                $supplier->is_active = $active;
                $supplier->save();
                app(AuditLogger::class)->record($active ? 'supplier_reactivated' : 'supplier_archived', actor: $actor,
                    metadata: ['supplier_id' => $supplier->id, 'supplier_uuid' => $supplier->uuid]);
            }

            return $suppliers->count();
        }, 3);
    }

    /** @param list<int> $supplierIds
     * @return list<int>
     */
    private function normalizeSupplierIds(array $supplierIds): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $supplierIds), fn (int $id): bool => $id > 0)));
    }
}
