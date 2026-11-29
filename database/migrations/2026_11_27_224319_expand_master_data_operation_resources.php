<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('master_data_operations', function (Blueprint $table) {
            $table->enum('resource', ['brands', 'categories', 'sizes', 'colors', 'suppliers', 'taxes', 'discounts'])->change();
        });
    }

    public function down(): void
    {
        if (DB::table('master_data_operations')->whereIn('resource', ['sizes', 'colors'])->exists()) {
            throw new RuntimeException('Cannot remove Master Data resource values while size or color operations exist.');
        }

        Schema::table('master_data_operations', function (Blueprint $table) {
            $table->enum('resource', ['brands', 'categories', 'suppliers', 'taxes', 'discounts'])->change();
        });
    }
};
