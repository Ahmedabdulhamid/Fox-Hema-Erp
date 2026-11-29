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
        Schema::table('master_data_operation_rows', function (Blueprint $table) {
            if (! Schema::hasColumn('master_data_operation_rows', 'chunk_number')) {
                $table->unsignedInteger('chunk_number')->nullable()->after('row_number');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('master_data_operation_rows', function (Blueprint $table) {
            if (Schema::hasColumn('master_data_operation_rows', 'chunk_number')) {
                $table->dropColumn('chunk_number');
            }
        });
    }
};
