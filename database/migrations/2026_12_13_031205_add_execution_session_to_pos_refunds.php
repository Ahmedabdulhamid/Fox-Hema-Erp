<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->foreignId('execution_pos_session_id')->nullable()->constrained('pos_sessions')->restrictOnDelete();
        });
        DB::statement('ALTER TABLE payment_refunds ADD CONSTRAINT chk_refund_execution_session CHECK (execution_pos_session_id IS NULL OR pos_session_id IS NOT NULL)');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $mariaDb = str_contains(strtolower(DB::selectOne('SELECT VERSION() AS version')->version), 'mariadb');
        DB::statement('ALTER TABLE payment_refunds'.($mariaDb ? ' DROP CONSTRAINT ' : ' DROP CHECK ').'chk_refund_execution_session');
        Schema::table('payment_refunds', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('execution_pos_session_id');
        });
    }
};
