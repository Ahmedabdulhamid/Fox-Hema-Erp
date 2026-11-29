<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->boolean('surcharge_enabled')->default(false)->after('available_in_pos');
            $table->enum('surcharge_type', ['fixed', 'percentage'])->nullable()->after('surcharge_enabled');
            $table->decimal('surcharge_value', 20, 4)->default(0)->after('surcharge_type');
        });

        Schema::table('payments', function (Blueprint $table): void {
            $table->decimal('base_amount', 20, 4)->nullable()->after('amount');
            $table->decimal('surcharge_amount', 20, 4)->default(0)->after('base_amount');
            $table->string('surcharge_type', 20)->nullable()->after('surcharge_amount');
            $table->decimal('surcharge_value', 20, 4)->nullable()->after('surcharge_type');
        });

        DB::statement("ALTER TABLE payment_methods ADD CONSTRAINT chk_payment_method_surcharge CHECK (surcharge_value >= 0 AND (surcharge_type <> 'percentage' OR surcharge_value <= 100) AND (surcharge_enabled = 0 OR (type <> 'cash' AND surcharge_type IS NOT NULL)))");
        DB::statement('ALTER TABLE payments ADD CONSTRAINT chk_payment_surcharge_amounts CHECK (base_amount IS NULL OR (base_amount > 0 AND surcharge_amount >= 0 AND amount = base_amount + surcharge_amount))');
    }

    public function down(): void
    {
        $drop = str_contains(strtolower(DB::selectOne('SELECT VERSION() AS version')->version), 'mariadb') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        DB::statement("ALTER TABLE payments {$drop} chk_payment_surcharge_amounts");
        DB::statement("ALTER TABLE payment_methods {$drop} chk_payment_method_surcharge");

        Schema::table('payments', function (Blueprint $table): void {
            $table->dropColumn(['base_amount', 'surcharge_amount', 'surcharge_type', 'surcharge_value']);
        });

        Schema::table('payment_methods', function (Blueprint $table): void {
            $table->dropColumn(['surcharge_enabled', 'surcharge_type', 'surcharge_value']);
        });
    }
};
