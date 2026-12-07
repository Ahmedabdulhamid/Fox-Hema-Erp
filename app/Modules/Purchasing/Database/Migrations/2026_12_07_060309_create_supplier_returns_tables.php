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
        Schema::create('supplier_returns', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('return_number', 80)->unique();
            $table->foreignId('purchase_receipt_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained()->restrictOnDelete();
            $table->date('return_date');
            $table->string('reason');
            $table->decimal('total_amount', 18, 4);
            $table->decimal('credit_amount', 18, 4)->default(0);
            $table->uuid('idempotency_key')->unique();
            $table->string('payload_fingerprint', 64);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('supplier_return_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('supplier_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_receipt_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('subtotal', 18, 4);
            $table->decimal('discount_amount', 18, 4);
            $table->decimal('tax_amount', 18, 4);
            $table->decimal('line_total', 18, 4);
            $table->foreignId('inventory_adjustment_id')->nullable()->constrained('inventory_adjustment_drafts')->restrictOnDelete();
            $table->timestamps();
        });
        Schema::create('supplier_return_bill_credits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_return_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_return_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_receipt_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('vendor_bill_id')->constrained()->restrictOnDelete();
            $table->foreignId('vendor_bill_item_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('amount', 18, 4);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('supplier_return_bill_credits');
        Schema::dropIfExists('supplier_return_items');
        Schema::dropIfExists('supplier_returns');
    }
};
