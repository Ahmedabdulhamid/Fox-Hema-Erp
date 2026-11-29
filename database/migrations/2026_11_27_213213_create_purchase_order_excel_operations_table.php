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
        Schema::create('purchase_order_excel_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->enum('type', ['import', 'export']);
            $table->enum('status', ['queued', 'running', 'completed', 'completed_with_errors', 'failed']);
            $table->string('source_path')->nullable();
            $table->string('result_path')->nullable();
            $table->json('selection')->nullable();
            $table->json('errors')->nullable();
            $table->unsignedInteger('total_orders')->default(0);
            $table->unsignedInteger('total_items')->default(0);
            $table->unsignedInteger('processed_orders')->default(0);
            $table->unsignedInteger('successful_orders')->default(0);
            $table->unsignedInteger('failed_orders')->default(0);
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_order_excel_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('operation_id')->constrained('purchase_order_excel_operations')->cascadeOnDelete();
            $table->string('import_reference', 100);
            $table->char('submission_uuid', 36)->unique();
            $table->foreignId('purchase_order_id')->nullable()->constrained('purchase_orders')->restrictOnDelete();
            $table->enum('status', ['pending', 'processing', 'completed', 'failed'])->default('pending');
            $table->json('error')->nullable();
            $table->timestamps();
            $table->unique(['operation_id', 'import_reference']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('purchase_order_excel_groups');
        Schema::dropIfExists('purchase_order_excel_operations');
    }
};
