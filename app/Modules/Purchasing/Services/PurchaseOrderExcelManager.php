<?php

namespace App\Modules\Purchasing\Services;

use App\Modules\AccessManagement\Models\User;
use App\Modules\Discounts\Models\Discount;
use App\Modules\Purchasing\Jobs\RunPurchaseOrderExport;
use App\Modules\Purchasing\Jobs\RunPurchaseOrderImport;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseOrderExcelGroup;
use App\Modules\Purchasing\Models\PurchaseOrderExcelOperation;
use App\Modules\Taxes\Models\Tax;
use App\Support\SharedPrivateStorage;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;
use Throwable;
use ZipArchive;

class PurchaseOrderExcelManager
{
    public function authorizeImport(User $actor): void
    {
        $access = app(PurchasingAccess::class);
        foreach ([PurchasingPermissions::ORDERS_VIEW, PurchasingPermissions::ORDERS_IMPORT, PurchasingPermissions::ORDERS_CREATE, PurchasingPermissions::ORDERS_CONFIRM, PurchasingPermissions::RECEIPTS_VIEW, PurchasingPermissions::RECEIPTS_CREATE, PurchasingPermissions::RECEIPTS_UPDATE, PurchasingPermissions::RECEIPTS_POST] as $permission) {
            $access->authorize($actor, $permission);
        }
    }

    public function authorizeExport(User $actor): void
    {
        app(PurchasingAccess::class)->authorize($actor, PurchasingPermissions::ORDERS_VIEW);
        app(PurchasingAccess::class)->authorize($actor, PurchasingPermissions::ORDERS_EXPORT);
    }

    public function template(User $actor, string $locale): string
    {
        $this->authorizeImport($actor);
        abort_unless(in_array($locale, ['ar', 'en'], true), 422);
        $path = $this->absolutePath('templates/purchase-orders-'.$locale.'-'.$actor->id.'.xlsx');
        app(PurchaseOrderWorkbook::class)->template($actor, $path, $locale);

        return $path;
    }

    public function submitImport(User $actor, UploadedFile $file): PurchaseOrderExcelOperation
    {
        $this->authorizeImport($actor);
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'mimes:xlsx', 'max:'.config('purchase-order-excel.max_file_kb')]])->validate();
        $operation = DB::transaction(function () use ($actor): PurchaseOrderExcelOperation {
            return PurchaseOrderExcelOperation::create(['actor_id' => $actor->id, 'type' => 'import', 'status' => 'queued',
                'selection' => ['submission_date' => now(config('app.timezone'))->toDateString()]]);
        });
        $path = 'purchase-order-excel/imports/'.$operation->uuid.'.xlsx';
        $storedPath = $this->absoluteStoredPath($path, 'create');
        if (Storage::disk(config('purchase-order-excel.disk'))->putFileAs('purchase-order-excel/imports', $file, $operation->uuid.'.xlsx') === false) {
            throw new \RuntimeException('Purchase order workbook could not be stored.');
        }
        app(SharedPrivateStorage::class)->restrictFile($storedPath);
        $operation->update(['source_path' => $path]);
        RunPurchaseOrderImport::dispatch($operation->id);

        return $operation;
    }

    public function submitExport(User $actor, ?array $ids = null, ?string $locale = null): PurchaseOrderExcelOperation
    {
        $this->authorizeExport($actor);
        $locale = in_array($locale, ['ar', 'en'], true) ? $locale : (app()->getLocale() === 'ar' ? 'ar' : 'en');
        $operation = PurchaseOrderExcelOperation::create(['actor_id' => $actor->id, 'type' => 'export', 'status' => 'queued', 'selection' => ['ids' => $ids, 'locale' => $locale]]);
        RunPurchaseOrderExport::dispatch($operation->id);

        return $operation;
    }

    public function runImport(int $operationId): void
    {
        $operation = PurchaseOrderExcelOperation::whereKey($operationId)->where('type', 'import')->firstOrFail();
        if (in_array($operation->status, ['completed', 'completed_with_errors'], true)) {
            return;
        }
        $operation->update(['status' => 'running', 'started_at' => $operation->started_at ?? now()]);
        $actor = User::findOrFail($operation->actor_id);
        $this->authorizeImport($actor);
        [$headers, $items, $rowNumbers] = $this->read($this->absoluteStoredPath($operation->source_path, 'traverse'));
        $operation->update(['total_orders' => count($headers), 'total_items' => array_sum(array_map('count', $items))]);
        $errors = [];
        foreach (array_chunk($headers, (int) config('purchase-order-excel.import_chunk'), true) as $headerChunk) {
            foreach ($headerChunk as $reference => $header) {
                $group = PurchaseOrderExcelGroup::firstOrCreate(
                    ['operation_id' => $operation->id, 'import_reference' => $reference],
                    ['submission_uuid' => (string) Str::uuid7(), 'status' => 'pending'],
                );
                if ($group->status === 'completed') {
                    continue;
                }
                try {
                    if (! isset($items[$reference]) || $items[$reference] === []) {
                        throw ValidationException::withMessages(['items' => 'No item rows belong to this purchase order.']);
                    }
                    DB::transaction(function () use ($actor, $header, $items, $reference, $group, $operation): void {
                        $group->lockForUpdate()->update(['status' => 'processing', 'error' => null]);
                        $data = $this->resolve($actor, $header, $items[$reference], (string) $operation->selection['submission_date']);
                        $orderService = app(PurchaseOrderService::class);
                        $receiptService = app(PurchaseReceiptService::class);
                        $order = $orderService->create($actor, $data, $group->submission_uuid);
                        if (in_array($order->status, ['draft', 'rfq'], true)) {
                            $order = $orderService->confirm($actor, $order, $orderService->revision($order));
                        }
                        $receipt = $order->receipts()->where('status', 'draft')->with('items.purchaseOrderItem')->first();
                        if ($receipt !== null) {
                            $receipt = $receiptService->update($actor, $receipt, ['items' => $receipt->items->map(fn ($item): array => ['id' => $item->id, 'quantity' => $item->expected_quantity, 'unit_cost' => $item->unit_cost])->all()], $receiptService->revision($receipt));
                            $receiptService->post($actor, $receipt, $receiptService->revision($receipt));
                        }
                        $order->refresh();
                        throw_unless(
                            $order->status === 'received',
                            ValidationException::withMessages(['status' => __('purchasing.excel.order_not_fully_received')]),
                        );
                        $group->update(['purchase_order_id' => $order->id, 'status' => 'completed']);
                    }, 3);
                } catch (Throwable $exception) {
                    $message = $exception instanceof ValidationException
                        ? implode(' ', $exception->validator->errors()->all())
                        : __('purchasing.excel.processing_failed');
                    $error = ['reference' => $reference, 'sheet' => 'Purchase Orders', 'row' => $rowNumbers[$reference] ?? null, 'message' => $message];
                    $group->update(['status' => 'failed', 'error' => $error]);
                    $errors[] = $error;
                }
                $operation->increment('processed_orders');
            }
        }
        foreach (array_diff(array_keys($items), array_keys($headers)) as $orphan) {
            $errors[] = ['reference' => $orphan, 'sheet' => 'Purchase Order Items', 'row' => $rowNumbers[$orphan] ?? null, 'message' => 'Item rows have no matching purchase-order header.'];
        }
        $successful = $operation->groups()->where('status', 'completed')->count();
        $failed = $operation->groups()->where('status', 'failed')->count() + count(array_diff(array_keys($items), array_keys($headers)));
        $operation->update(['status' => $failed > 0 ? ($successful > 0 ? 'completed_with_errors' : 'failed') : 'completed', 'successful_orders' => $successful, 'failed_orders' => max(0, $failed), 'errors' => $errors, 'finished_at' => now()]);
    }

    public function runExport(int $operationId): void
    {
        $operation = PurchaseOrderExcelOperation::whereKey($operationId)->where('type', 'export')->firstOrFail();
        if ($operation->status === 'completed') {
            return;
        }
        $actor = User::findOrFail($operation->actor_id);
        $this->authorizeExport($actor);
        $operation->update(['status' => 'running', 'started_at' => now()]);
        $query = app(PurchasingAccess::class)->scopeOrders(PurchaseOrder::query(), $actor)
            ->with(['supplier', 'location', 'items.variant.product', 'items.variant.color', 'items.variant.size', 'receipts', 'vendorBills'])->orderBy('id');
        $ids = $operation->selection['ids'] ?? null;
        if (is_array($ids)) {
            $query->whereKey(array_map('intval', $ids));
        }
        $total = (clone $query)->count();
        $orders = $query->lazyById((int) config('purchase-order-excel.export_chunk'));
        $relative = 'purchase-order-excel/exports/'.$operation->uuid.'.xlsx';
        $locale = in_array($operation->selection['locale'] ?? null, ['ar', 'en'], true)
            ? $operation->selection['locale']
            : 'en';
        $path = $this->absoluteStoredPath($relative, 'create');
        if (file_exists($path) || is_link($path)) {
            throw new \RuntimeException('Purchase order export already exists.');
        }
        app(PurchaseOrderWorkbook::class)->writeExport($path, $orders, $locale);
        app(SharedPrivateStorage::class)->restrictFile($path);
        $operation->update(['status' => 'completed', 'result_path' => $relative, 'total_orders' => $total,
            'processed_orders' => $total, 'successful_orders' => $total, 'finished_at' => now()]);
    }

    public function failOperation(int $operationId): void
    {
        PurchaseOrderExcelOperation::whereKey($operationId)->whereIn('status', ['queued', 'running'])->update(['status' => 'failed', 'finished_at' => now()]);
    }

    public function authorizeDownload(User $actor, PurchaseOrderExcelOperation $operation): void
    {
        $operation->type === 'import' ? $this->authorizeImport($actor) : $this->authorizeExport($actor);
        abort_unless((int) $operation->actor_id === (int) $actor->id || $actor->isGlobalSuperAdmin(), 403);
    }

    public function downloadPath(string $relative): string
    {
        $path = $this->absoluteStoredPath($relative, 'traverse');
        app(SharedPrivateStorage::class)->assertReadableFile($path);

        return $path;
    }

    private function read(string $path): array
    {
        $this->inspect($path);
        $reader = new Reader(new Options);
        $reader->open($path);
        $headers = $items = $rowNumbers = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheetKinds = ['Purchase Orders' => 'orders', 'Purchase Order Items' => 'items', 'Instructions' => 'instructions', 'References' => 'references',
                    'أوامر الشراء' => 'orders', 'بنود أوامر الشراء' => 'items', 'التعليمات' => 'instructions', 'المراجع' => 'references'];
                if (! isset($sheetKinds[$sheet->getName()])) {
                    throw ValidationException::withMessages(['file' => 'Unexpected worksheet.']);
                }
                $kind = $sheetKinds[$sheet->getName()];
                if (! in_array($kind, ['orders', 'items'], true)) {
                    continue;
                }
                $columns = $kind === 'orders' ? PurchaseOrderWorkbook::HEADERS : PurchaseOrderWorkbook::ITEMS;
                foreach ($sheet->getRowIterator() as $number => $row) {
                    if ($number === 1) {
                        if ($kind === 'items' && count($row->getCells()) === 7) {
                            $columns = ['import_reference', 'product_variant', 'quantity', 'unit_price', 'discount', 'taxes', 'notes'];
                        }

                        continue;
                    }
                    $values = array_map(fn ($cell): string => $this->cellValue($cell->getValue()), $row->getCells());
                    if (count(array_filter($values, fn (string $value): bool => $value !== '')) === 0) {
                        continue;
                    }
                    $data = array_combine($columns, array_pad(array_slice($values, 0, count($columns)), count($columns), ''));
                    $reference = $data['import_reference'];
                    if ($reference === '' || mb_strlen($reference) > 100) {
                        throw ValidationException::withMessages(['file' => $sheet->getName().' row '.$number.': invalid import reference.']);
                    }
                    $rowNumbers[$reference] ??= $number;
                    if ($kind === 'orders') {
                        throw_if(isset($headers[$reference]), ValidationException::withMessages(['file' => 'Duplicate purchase-order reference '.$reference.'.']));
                        $headers[$reference] = $data;
                        throw_if(count($headers) > config('purchase-order-excel.max_orders'), ValidationException::withMessages(['file' => 'Purchase-order limit exceeded.']));
                    } else {
                        $items[$reference][] = $data;
                        throw_if(array_sum(array_map('count', $items)) > config('purchase-order-excel.max_items'), ValidationException::withMessages(['file' => 'Workbook item limit exceeded.']));
                        throw_if(count($items[$reference]) > config('purchase-order-excel.max_items_per_order'), ValidationException::withMessages(['file' => 'Items-per-order limit exceeded for '.$reference.'.']));
                    }
                }
            }
        } finally {
            $reader->close();
        }

        return [$headers, $items, $rowNumbers];
    }

    private function inspect(string $path): void
    {
        $zip = new ZipArchive;
        throw_unless($zip->open($path) === true, ValidationException::withMessages(['file' => 'The upload is not a valid XLSX workbook.']));
        try {
            throw_if($zip->numFiles > 5000 || $zip->locateName('[Content_Types].xml') === false || $zip->locateName('xl/workbook.xml') === false, ValidationException::withMessages(['file' => 'The workbook archive is invalid or too complex.']));
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $name = (string) $zip->getNameIndex($index);
                throw_if(str_contains(strtolower($name), 'vbaproject') || str_starts_with($name, 'xl/externalLinks/'), ValidationException::withMessages(['file' => 'Executable or externally linked workbooks are not allowed.']));
                if (preg_match('#^xl/worksheets/sheet\d+\.xml$#', $name) === 1) {
                    $xml = (string) $zip->getFromIndex($index);
                    throw_if(str_contains($xml, '<f>') || str_contains($xml, '<f '), ValidationException::withMessages(['file' => 'Formula cells are not allowed in purchase-order imports.']));
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function resolve(User $actor, array $header, array $rows, string $submissionDate): array
    {
        $supplier = app(PurchaseOrderService::class)->suppliers($actor)->get()->first(fn ($record): bool => ($record->code.' | '.$record->name) === $header['supplier']);
        $location = app(PurchasingAccess::class)->locations($actor)->get()->first(fn ($record): bool => ($record->code.' | '.$record->name) === $header['receiving_location']);
        throw_unless($supplier && $location, ValidationException::withMessages(['relationships' => 'Supplier or receiving location is invalid or unauthorized.']));
        $products = app(PurchaseOrderProductSelection::class)->products($actor)->with(['brand', 'variants.color', 'variants.size'])->orderBy('name')->orderBy('id')->get();
        $productOptions = collect();
        $variantOptions = collect();
        $usedLabels = [];
        foreach ($products as $product) {
            $base = implode(' | ', array_filter([$product->name, $product->brand?->name, $product->default_sku]));
            $number = ($usedLabels[$base] ?? 0) + 1;
            $usedLabels[$base] = $number;
            $productOptions->put($number === 1 ? $base : $base.' ('.$number.')', $product);
            foreach ($product->variants->where('is_active', true)->reject->isUnallocated() as $variant) {
                $variantOptions->put(implode(' | ', array_filter([$product->name, $variant->color?->name, $variant->size?->name, $variant->sku])), $variant);
                $variantOptions->put(implode(' | ', array_filter([$product->name, $product->brand?->name, $variant->color?->name, $variant->size?->name, $variant->sku])), $variant);
            }
        }
        $discounts = Discount::query()->get()->keyBy(fn ($record): string => $record->code.' | '.$record->name);
        $taxes = Tax::query()->get()->keyBy(fn ($record): string => $record->code.' | '.$record->name);
        $items = [];
        foreach ($rows as $index => $row) {
            $variant = $variantOptions->get($row['product_variant'] ?? '');
            $product = isset($row['product']) ? $productOptions->get($row['product']) : $variant?->product;
            throw_unless($product, ValidationException::withMessages(['items.'.$index.'.product' => 'Product is invalid, inactive, or unauthorized.']));
            $modeLabels = ['Unknown sizes' => 'unknown', 'Known sizes' => 'known', 'Standard' => 'standard', 'مقاسات غير معروفة' => 'unknown', 'مقاسات معروفة' => 'known', 'قياسي' => 'standard'];
            $mode = isset($row['receiving_mode'])
                ? ($modeLabels[$row['receiving_mode']] ?? $row['receiving_mode'])
                : app(PurchaseOrderProductSelection::class)->formState($variant)['receiving_mode'];
            if ($mode !== 'unknown') {
                throw_unless($variant, ValidationException::withMessages(['items.'.$index.'.variant' => 'Choose an active variant belonging to the selected product.']));
            }
            if ($variant && (int) $variant->product_id !== (int) $product->id) {
                throw ValidationException::withMessages(['items.'.$index.'.variant' => 'The selected variant does not belong to the selected product.']);
            }
            $taxIds = [];
            foreach (array_filter(array_map('trim', explode(';', $row['taxes']))) as $label) {
                throw_unless($taxes->has($label), ValidationException::withMessages(['items.'.$index.'.taxes' => 'Tax is invalid.']));
                $taxIds[] = $taxes[$label]->id;
            }
            $discountId = $row['discount'] === '' ? null : $discounts->get($row['discount'])?->id;
            throw_if($row['discount'] !== '' && $discountId === null, ValidationException::withMessages(['items.'.$index.'.discount' => 'Discount is invalid.']));
            $items[] = ['product_id' => $product->id, 'receiving_mode' => $mode, 'variant_id' => $variant?->id,
                'quantity' => $row['quantity'], 'unit_price' => $row['unit_price'], 'discount_id' => $discountId,
                'tax_ids' => $taxIds, 'notes' => $row['notes'] ?: null];
        }

        return ['supplier_id' => $supplier->id, 'location_id' => $location->id,
            'order_date' => $this->date($header['order_date'] ?? '', 'order_date') ?? $submissionDate,
            'expected_date' => $this->date($header['expected_date'] ?? '', 'expected_date'),
            'notes' => $header['notes'] ?: null, 'items' => $items];
    }

    private function cellValue(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }
        if ($value !== null && ! is_string($value) && ! is_int($value) && ! is_float($value)) {
            throw ValidationException::withMessages(['file' => 'Unsupported cell value.']);
        }

        return trim((string) $value);
    }

    private function date(string $value, string $field): ?string
    {
        if ($value === '') {
            return null;
        }
        foreach (['!Y-m-d', '!d/m/Y'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone(config('app.timezone')));
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format(substr($format, 1)) === $value) {
                return $date->format('Y-m-d');
            }
        }
        if (is_numeric($value)) {
            $serial = (int) floor((float) $value);
            if ($serial >= 1 && $serial <= 2958465) {
                return CarbonImmutable::create(1899, 12, 30, 0, 0, 0, config('app.timezone'))->addDays($serial)->toDateString();
            }
        }

        throw ValidationException::withMessages([$field => 'Use a valid date in DD/MM/YYYY format.']);
    }

    private function absolutePath(string $relative): string
    {
        $disk = Storage::disk(config('purchase-order-excel.disk'));
        app(SharedPrivateStorage::class)->directory($disk->path(''), 'purchase-order-excel', 'create');
        $path = storage_path('app/private/purchase-order-excel/'.$relative);
        $directory = dirname($path);
        if (is_link($directory) || (! is_dir($directory) && ! @mkdir($directory, 0700, true) && ! is_dir($directory))) {
            throw new \RuntimeException('Purchase order template storage is unavailable.');
        }
        if (! is_writable($directory) || (PHP_OS_FAMILY !== 'Windows' && ! is_executable($directory))) {
            throw new \RuntimeException('Purchase order template storage is not writable.');
        }

        return $path;
    }

    private function absoluteStoredPath(string $relative, string $access): string
    {
        $relative = str_replace('\\', '/', $relative);
        if (! preg_match('/\Apurchase-order-excel\/(?:imports|exports)\/[a-f0-9-]{36}\.xlsx\z/D', $relative)) {
            throw new \RuntimeException('Unsafe purchase order workbook path.');
        }
        $disk = Storage::disk(config('purchase-order-excel.disk'));
        $directory = app(SharedPrivateStorage::class)->directory($disk->path(''), dirname($relative), $access);
        $path = $directory.DIRECTORY_SEPARATOR.basename($relative);
        if ($access === 'traverse') {
            app(SharedPrivateStorage::class)->assertReadableFile($path);
        } elseif (file_exists($path) || is_link($path)) {
            throw new \RuntimeException('Purchase order workbook already exists.');
        }

        return $path;
    }
}
