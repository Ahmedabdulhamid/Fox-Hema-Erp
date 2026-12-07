<?php

namespace App\Providers;

use App\Filament\ReadModelCache;
use App\Filament\ReadModelCacheObserver;
use App\Modules\AccessManagement\Services\DocumentNumberService;
use App\Modules\AccessManagement\Services\ModuleDiscovery;
use App\Modules\AccessManagement\Services\ModuleMigrator;
use App\Modules\Inventory\Models\QuarantineReceipt;
use App\Modules\Inventory\Models\SizeAllocation;
use App\Modules\Inventory\Models\StockBalance;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Policies\QuarantineReceiptPolicy;
use App\Modules\Inventory\Policies\SizeAllocationPolicy;
use App\Modules\Inventory\Policies\StockBalancePolicy;
use App\Modules\Inventory\Policies\StockMovementPolicy;
use App\Modules\Inventory\Policies\StockReplenishmentRequestPolicy;
use App\Modules\InventoryCosting\Services\AdjustmentValuationService;
use App\Modules\InventoryCosting\Services\SalesReturnValuationService;
use App\Modules\InventoryCosting\Services\StockIssueValuationService;
use App\Modules\InventoryCosting\Services\StockTransferValuationService;
use App\Modules\Payments\Models\Customer;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\PaymentAllocation;
use App\Modules\Payments\Models\PaymentMethod;
use App\Modules\Payments\Models\PaymentRefund;
use App\Modules\Payments\Observers\CustomerDocumentObserver;
use App\Modules\Payments\Observers\PaymentMethodObserver;
use App\Modules\Payments\Policies\CustomerPaymentPolicy;
use App\Modules\Payments\Policies\CustomerPolicy;
use App\Modules\Payments\Policies\PaymentAllocationPolicy;
use App\Modules\Payments\Policies\PaymentMethodPolicy;
use App\Modules\Payments\Policies\PaymentRefundPolicy;
use App\Modules\Payments\Services\CustomerAccess;
use App\Modules\POS\Models\PosCashMovement;
use App\Modules\POS\Models\PosDevice;
use App\Modules\POS\Models\PosDevicePaymentMethod;
use App\Modules\POS\Models\PosSession;
use App\Modules\POS\Models\PosSessionTender;
use App\Modules\POS\Models\PosTransaction;
use App\Modules\POS\Models\StockReplenishmentRequest;
use App\Modules\POS\Observers\PosDeviceObserver;
use App\Modules\POS\Observers\PosReadModelObserver;
use App\Modules\Products\Filament\VariantInventoryValuationPanel;
use App\Modules\Purchasing\Models\PurchaseOrder;
use App\Modules\Purchasing\Models\PurchaseReceipt;
use App\Modules\Purchasing\Models\Supplier;
use App\Modules\Purchasing\Models\VendorBill;
use App\Modules\Purchasing\Models\VendorPayment;
use App\Modules\Purchasing\Observers\VendorBillObserver;
use App\Modules\Purchasing\Observers\VendorPaymentObserver;
use App\Modules\Purchasing\Policies\PurchaseOrderPolicy;
use App\Modules\Purchasing\Policies\PurchaseReceiptPolicy;
use App\Modules\Purchasing\Policies\SupplierPolicy;
use App\Modules\Purchasing\Policies\VendorBillPolicy;
use App\Modules\Purchasing\Policies\VendorPaymentPolicy;
use App\Modules\Purchasing\Services\PurchaseReceiptService;
use App\Modules\Sales\Models\SalesCreditNote;
use App\Modules\Sales\Models\SalesDelivery;
use App\Modules\Sales\Models\SalesInvoice;
use App\Modules\Sales\Models\SalesOrder;
use App\Modules\Sales\Models\SalesReturn;
use App\Modules\Sales\Policies\SalesCreditNotePolicy;
use App\Modules\Sales\Policies\SalesDeliveryPolicy;
use App\Modules\Sales\Policies\SalesInvoicePolicy;
use App\Modules\Sales\Policies\SalesOrderPolicy;
use App\Modules\Sales\Policies\SalesReturnPolicy;
use App\Modules\StockTransfer\Models\StockTransfer;
use App\Modules\StockTransfer\Policies\StockTransferPolicy;
use App\Modules\Treasury\Models\TreasuryAccount;
use App\Modules\Treasury\Models\TreasuryOperation;
use App\Modules\Treasury\Observers\TreasuryAccountObserver;
use App\Modules\Treasury\Observers\TreasuryOperationObserver;
use App\Modules\Treasury\Policies\TreasuryAccountPolicy;
use App\Modules\Treasury\Policies\TreasuryOperationPolicy;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ReadModelCache::class);
        $this->app->scoped(AdjustmentValuationService::class);
        $this->app->scoped(StockIssueValuationService::class);
        $this->app->scoped(StockTransferValuationService::class);
        $this->app->scoped(SalesReturnValuationService::class);
        $this->app->scoped(PurchaseReceiptService::class);
        $this->app->scoped(DocumentNumberService::class);
        $this->app->scoped(CustomerAccess::class);
        $this->app->extend('migrator', function (Migrator $migrator, $app): ModuleMigrator {
            $ordered = new ModuleMigrator($app['migration.repository'], $app['db'], $app['files'], $app['events']);
            foreach ($migrator->paths() as $path) {
                $ordered->path($path);
            }

            return $ordered;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(TransactionRolledBack::class, function (TransactionRolledBack $event): void {
            app(ReadModelCache::class)->discardPendingInvalidations($event->connection);
        });
        PosDevice::observe(PosDeviceObserver::class);
        foreach ([
            PosDevice::class,
            PosDevicePaymentMethod::class,
            PosSession::class,
            PosSessionTender::class,
            PosCashMovement::class,
            PosTransaction::class,
        ] as $model) {
            $model::observe(PosReadModelObserver::class);
        }
        foreach (config('read_cache.models', []) as $model) {
            foreach (['saved', 'deleted', 'restored'] as $event) {
                Event::listen('eloquent.'.$event.': '.$model, [ReadModelCacheObserver::class, $event]);
            }
        }
        foreach ([Customer::class, Payment::class, PaymentAllocation::class, PaymentRefund::class] as $model) {
            $model::observe(CustomerDocumentObserver::class);
        }
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Payment::class, CustomerPaymentPolicy::class);
        Gate::policy(PaymentAllocation::class, PaymentAllocationPolicy::class);
        Gate::policy(PaymentRefund::class, PaymentRefundPolicy::class);
        $this->loadViewsFrom(app_path('Modules/Payments/Resources/views'), 'payments');
        PaymentMethod::observe(PaymentMethodObserver::class);
        Gate::policy(PaymentMethod::class, PaymentMethodPolicy::class);
        TreasuryAccount::observe(TreasuryAccountObserver::class);
        TreasuryOperation::observe(TreasuryOperationObserver::class);
        VendorBill::observe(VendorBillObserver::class);
        VendorPayment::observe(VendorPaymentObserver::class);
        Livewire::component('variant-inventory-valuation', VariantInventoryValuationPanel::class);
        $this->loadMigrationsFrom(app(ModuleDiscovery::class)->migrationPaths());
        Gate::policy(SalesOrder::class, SalesOrderPolicy::class);
        Gate::policy(SalesDelivery::class, SalesDeliveryPolicy::class);
        Gate::policy(SalesInvoice::class, SalesInvoicePolicy::class);
        Gate::policy(SalesCreditNote::class, SalesCreditNotePolicy::class);
        Gate::policy(SalesReturn::class, SalesReturnPolicy::class);
        Gate::policy(QuarantineReceipt::class, QuarantineReceiptPolicy::class);
        Gate::policy(StockBalance::class, StockBalancePolicy::class);
        Gate::policy(SizeAllocation::class, SizeAllocationPolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(StockReplenishmentRequest::class, StockReplenishmentRequestPolicy::class);
        Gate::policy(StockTransfer::class, StockTransferPolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(PurchaseOrder::class, PurchaseOrderPolicy::class);
        Gate::policy(PurchaseReceipt::class, PurchaseReceiptPolicy::class);
        Gate::policy(VendorBill::class, VendorBillPolicy::class);
        Gate::policy(VendorPayment::class, VendorPaymentPolicy::class);
        Gate::policy(TreasuryAccount::class, TreasuryAccountPolicy::class);
        Gate::policy(TreasuryOperation::class, TreasuryOperationPolicy::class);
        $this->loadViewsFrom(app_path('Modules/Treasury/Resources/views'), 'treasury');
        $this->loadViewsFrom(app_path('Modules/Purchasing/Resources/views'), 'purchasing');
        $this->loadViewsFrom(app_path('Modules/Sales/Resources/views'), 'sales');
    }
}
