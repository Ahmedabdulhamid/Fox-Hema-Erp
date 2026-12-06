<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('inventory_adjustment_drafts', function (Blueprint $table): void {
            $table->decimal('acquisition_unit_cost', 18, 6)->nullable()->after('physical_quantity');
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->after('updated_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable()->after('cancelled_by');
            $table->string('cancellation_reason')->nullable()->after('cancelled_at');
            $table->foreignId('posted_by')->nullable()->after('cancellation_reason')->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable()->after('posted_by');
            $table->foreignId('reversed_by')->nullable()->after('posted_at')->constrained('users')->restrictOnDelete();
            $table->timestamp('reversed_at')->nullable()->after('reversed_by');
            $table->string('reversal_reason')->nullable()->after('reversed_at');
            $table->foreignId('stock_movement_id')->nullable()->after('reversal_reason')->constrained('stock_movements')->restrictOnDelete();
            $table->foreignId('reversal_stock_movement_id')->nullable()->after('stock_movement_id')->constrained('stock_movements')->restrictOnDelete();
        });
        Schema::table('inventory_cost_entries', function (Blueprint $table): void {
            $table->foreignId('reverses_cost_entry_id')->nullable()->unique()->constrained('inventory_cost_entries')->restrictOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_cost_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reverses_cost_entry_id');
        });
        Schema::table('inventory_adjustment_drafts', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reversal_stock_movement_id');
            $table->dropConstrainedForeignId('stock_movement_id');
            $table->dropConstrainedForeignId('reversed_by');
            $table->dropConstrainedForeignId('posted_by');
            $table->dropConstrainedForeignId('cancelled_by');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn(['acquisition_unit_cost', 'cancelled_at', 'cancellation_reason', 'posted_at', 'reversed_at', 'reversal_reason']);
        });
    }
};
