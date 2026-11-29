<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('master_data_operations')) {
            Schema::create('master_data_operations', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->enum('resource', ['brands', 'categories', 'sizes', 'colors', 'suppliers', 'taxes', 'discounts']);
                $table->enum('operation', ['import', 'export']);
                $table->string('status', 24)->default('pending');
                $table->foreignId('actor_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedBigInteger('location_id')->nullable();
                $table->string('locale', 2)->default('en');
                $table->string('mode', 24)->nullable();
                $table->string('source_hash', 64)->nullable();
                $table->string('access_fingerprint', 64);
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('processed_rows')->default(0);
                $table->unsignedInteger('successful_rows')->default(0);
                $table->unsignedInteger('failed_rows')->default(0);
                $table->json('selected_ids')->nullable();
                $table->json('errors')->nullable();
                $table->uuid('lease_token')->nullable();
                $table->timestamp('lease_until')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->timestamps();
                $table->index(['resource', 'operation', 'status', 'created_at'], 'md_op_resource_status_idx');
                $table->index(['actor_id', 'location_id', 'created_at'], 'md_op_actor_scope_idx');
            });
        }

        if (! Schema::hasTable('master_data_operation_chunks')) {
            Schema::create('master_data_operation_chunks', function (Blueprint $table) {
                $table->id();
                $table->foreignId('operation_id')->constrained('master_data_operations')->cascadeOnDelete();
                $table->unsignedInteger('chunk_number');
                $table->string('status', 24)->default('pending');
                $table->unsignedInteger('processed_rows')->default(0);
                $table->unsignedInteger('successful_rows')->default(0);
                $table->unsignedInteger('failed_rows')->default(0);
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();
                $table->unique(['operation_id', 'chunk_number']);
            });
        }

        if (! Schema::hasTable('master_data_operation_rows')) {
            Schema::create('master_data_operation_rows', function (Blueprint $table) {
                $table->id();
                $table->foreignId('operation_id')->constrained('master_data_operations')->cascadeOnDelete();
                $table->unsignedInteger('row_number');
                $table->string('status', 16);
                $table->text('message')->nullable();
                $table->json('data')->nullable();
                $table->timestamps();
                $table->unique(['operation_id', 'row_number']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('master_data_operation_rows');
        Schema::dropIfExists('master_data_operation_chunks');
        Schema::dropIfExists('master_data_operations');
    }
};
