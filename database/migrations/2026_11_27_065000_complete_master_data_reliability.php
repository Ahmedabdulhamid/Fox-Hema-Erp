<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('master_data_operations', function (Blueprint $table) {
            if (! Schema::hasColumn('master_data_operations', 'filter_state')) {
                $table->json('filter_state')->nullable()->after('selected_ids');
            }
            if (! Schema::hasColumn('master_data_operations', 'search')) {
                $table->string('search', 255)->nullable()->after('filter_state');
            }
            if (! Schema::hasColumn('master_data_operations', 'selection_type')) {
                $table->string('selection_type', 16)->nullable()->after('search');
            }
            if (! Schema::hasColumn('master_data_operations', 'notification_sent')) {
                $table->boolean('notification_sent')->default(false)->after('finished_at');
            }
        });

        Schema::table('master_data_operation_chunks', function (Blueprint $table) {
            if (! Schema::hasColumn('master_data_operation_chunks', 'lease_token')) {
                $table->uuid('lease_token')->nullable()->after('status');
            }
            if (! Schema::hasColumn('master_data_operation_chunks', 'lease_until')) {
                $table->timestamp('lease_until')->nullable()->after('lease_token');
            }
        });
    }

    public function down(): void
    {
        Schema::table('master_data_operation_chunks', function (Blueprint $table) {
            if (Schema::hasColumn('master_data_operation_chunks', 'lease_until')) {
                $table->dropColumn('lease_until');
            }
            if (Schema::hasColumn('master_data_operation_chunks', 'lease_token')) {
                $table->dropColumn('lease_token');
            }
        });
        Schema::table('master_data_operations', function (Blueprint $table) {
            foreach (['filter_state', 'search', 'selection_type', 'notification_sent'] as $column) {
                if (Schema::hasColumn('master_data_operations', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
