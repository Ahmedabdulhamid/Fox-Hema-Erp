<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pos_stock_replenishment_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('location_id')->constrained('locations')->restrictOnDelete();
            $table->foreignId('variant_id')->constrained('product_variants')->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->uuid('idempotency_key')->unique();
            $table->string('product_name');
            $table->text('variant_image_path')->nullable();
            $table->text('product_image_path')->nullable();
            $table->string('color')->nullable();
            $table->string('size')->nullable();
            $table->decimal('available_quantity', 18, 4)->default(0);
            $table->decimal('requested_quantity', 18, 4);
            $table->text('notes')->nullable();
            $table->dateTime('requested_at');
            $table->decimal('approved_quantity', 18, 4)->nullable();
            $table->text('approval_notes')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->dateTime('fulfilled_at')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected', 'fulfilled'])->default('pending');
            $table->index(['location_id', 'status', 'requested_at'], 'idx_pos_stock_requests_branch_status');
            $table->index(['variant_id', 'location_id'], 'idx_pos_stock_requests_variant_branch');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_stock_replenishment_requests');
    }
};
