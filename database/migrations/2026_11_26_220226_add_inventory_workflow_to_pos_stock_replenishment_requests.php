<?php

use App\Modules\Inventory\Services\InventoryPermissions;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->addWorkflowColumns();
        $this->normalizeStatuses();

        $this->createTransferLinksTable();

        $this->registerPermissions();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Forward-only: approval history, fulfillment links, and permission assignments are preserved.
    }

    private function addWorkflowColumns(): void
    {
        $columns = [
            'approved_quantity' => fn (Blueprint $table) => $table->decimal('approved_quantity', 18, 4)->nullable()->after('requested_quantity'),
            'approval_notes' => fn (Blueprint $table) => $table->text('approval_notes')->nullable()->after('notes'),
            'approved_by' => fn (Blueprint $table) => $table->foreignId('approved_by')->nullable()->after('requested_by')->constrained('users')->nullOnDelete(),
            'approved_at' => fn (Blueprint $table) => $table->dateTime('approved_at')->nullable()->after('approved_by'),
            'rejected_by' => fn (Blueprint $table) => $table->foreignId('rejected_by')->nullable()->after('approved_at')->constrained('users')->nullOnDelete(),
            'rejected_at' => fn (Blueprint $table) => $table->dateTime('rejected_at')->nullable()->after('rejected_by'),
            'rejection_reason' => fn (Blueprint $table) => $table->text('rejection_reason')->nullable()->after('rejected_at'),
            'fulfilled_at' => fn (Blueprint $table) => $table->dateTime('fulfilled_at')->nullable()->after('rejection_reason'),
        ];

        foreach ($columns as $column => $definition) {
            if (! Schema::hasColumn('pos_stock_replenishment_requests', $column)) {
                Schema::table('pos_stock_replenishment_requests', fn (Blueprint $table) => $definition($table));
            }
        }
    }

    private function normalizeStatuses(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE pos_stock_replenishment_requests MODIFY status ENUM('pending','resolved','dismissed','approved','rejected','fulfilled') NOT NULL DEFAULT 'pending'");
        }

        DB::table('pos_stock_replenishment_requests')->where('status', 'resolved')->update([
            'status' => 'approved',
            'approved_quantity' => DB::raw('requested_quantity'),
        ]);
        DB::table('pos_stock_replenishment_requests')->where('status', 'dismissed')->update(['status' => 'rejected']);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE pos_stock_replenishment_requests MODIFY status ENUM('pending','approved','rejected','fulfilled') NOT NULL DEFAULT 'pending'");
        }
    }

    private function createTransferLinksTable(): void
    {
        if (Schema::hasTable('stock_replenishment_request_transfers')) {
            if (DB::table('stock_replenishment_request_transfers')->exists()) {
                throw new LogicException('The incomplete replenishment transfer linkage table contains data and cannot be rebuilt automatically.');
            }

            Schema::drop('stock_replenishment_request_transfers');
        }

        Schema::create('stock_replenishment_request_transfers', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('stock_replenishment_request_id');
            $table->unsignedBigInteger('stock_transfer_id');
            $table->unsignedBigInteger('linked_by')->nullable();
            $table->timestamps();
            $table->foreign('stock_replenishment_request_id', 'fk_srr_transfer_request')
                ->references('id')->on('pos_stock_replenishment_requests')->restrictOnDelete();
            $table->foreign('stock_transfer_id', 'fk_srr_transfer_stock_transfer')
                ->references('id')->on('stock_transfers')->restrictOnDelete();
            $table->foreign('linked_by', 'fk_srr_transfer_linked_by')
                ->references('id')->on('users')->nullOnDelete();
            $table->unique(['stock_replenishment_request_id', 'stock_transfer_id'], 'uq_replenishment_request_transfer');
            $table->unique('stock_transfer_id', 'uq_replenishment_transfer_claim');
        });
    }

    private function registerPermissions(): void
    {
        $permissionModel = config('permission.models.permission');
        $permissions = collect([
            InventoryPermissions::REPLENISHMENT_REQUESTS_LIST,
            InventoryPermissions::REPLENISHMENT_REQUESTS_VIEW,
            InventoryPermissions::REPLENISHMENT_REQUESTS_APPROVE,
            InventoryPermissions::REPLENISHMENT_REQUESTS_REJECT,
        ])->map(fn (string $name) => $permissionModel::query()->firstOrCreate(['name' => $name, 'guard_name' => 'web']));

        $inventoryModuleId = DB::table('modules')->where('code', 'inventory')->value('id');
        if ($inventoryModuleId !== null) {
            foreach ($permissions as $permission) {
                DB::table('modules_permissions')->insertOrIgnore([
                    'module_id' => $inventoryModuleId,
                    'permission_id' => $permission->getKey(),
                ]);
            }
        }

        $legacyPermissionId = DB::table(config('permission.table_names.permissions'))
            ->where('name', 'pos.stock_requests.manage')->where('guard_name', 'web')->value('id');
        if ($legacyPermissionId !== null) {
            foreach ($permissions as $permission) {
                DB::table(config('permission.table_names.role_has_permissions'))
                    ->selectRaw('role_id, ? as permission_id', [$permission->getKey()])
                    ->where('permission_id', $legacyPermissionId)
                    ->get()
                    ->each(fn ($assignment) => DB::table(config('permission.table_names.role_has_permissions'))->insertOrIgnore((array) $assignment));

                DB::table(config('permission.table_names.model_has_permissions'))
                    ->where('permission_id', $legacyPermissionId)
                    ->get()
                    ->each(function ($assignment) use ($permission): void {
                        $copy = (array) $assignment;
                        $copy['permission_id'] = $permission->getKey();
                        DB::table(config('permission.table_names.model_has_permissions'))->insertOrIgnore($copy);
                    });
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
