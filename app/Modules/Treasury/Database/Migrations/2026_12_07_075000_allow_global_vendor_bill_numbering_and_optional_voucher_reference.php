<?php

use App\Modules\Treasury\Services\FinancialNumberingConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        app(FinancialNumberingConstraints::class)->ensure(['BILL']);

        Schema::table('treasury_operations', function (Blueprint $table): void {
            $table->string('source_reference', 191)->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new LogicException('Allocated financial numbers and optional external references must be preserved.');
    }
};
