<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_cash_movements', function (Blueprint $table): void {
            $table->unique(['treasury_operation_id', 'pos_session_id'], 'uq_pos_cash_operation_session');
            $table->dropUnique('pos_cash_movements_treasury_operation_id_unique');
        });
    }

    public function down(): void
    {
        $hasMultipleShiftMovements = DB::table('pos_cash_movements')
            ->whereNotNull('treasury_operation_id')
            ->select('treasury_operation_id')
            ->groupBy('treasury_operation_id')
            ->havingRaw('COUNT(*) > 1')
            ->exists();
        if ($hasMultipleShiftMovements) {
            throw new RuntimeException('Cannot restore one movement per Treasury operation while transfer legs exist.');
        }

        Schema::table('pos_cash_movements', function (Blueprint $table): void {
            $table->unique('treasury_operation_id', 'pos_cash_movements_treasury_operation_id_unique');
            $table->dropUnique('uq_pos_cash_operation_session');
        });
    }
};
