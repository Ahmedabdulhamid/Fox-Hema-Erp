<?php

use App\Modules\Treasury\Services\FinancialNumberingConstraints;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        app(FinancialNumberingConstraints::class)->ensure(['INV']);
        Schema::table('sales_invoices', function (Blueprint $table): void {
            $table->index(['location_id', 'status', 'invoice_date', 'id'], 'idx_sales_invoice_search_branch_date');
            $table->index(['status', 'invoice_date', 'id'], 'idx_sales_invoice_search_date');
        });
        Schema::table('document_numbers', function (Blueprint $table): void {
            $table->unsignedBigInteger('global_sequence_value')
                ->nullable()
                ->storedAs("CASE WHEN location_id IS NULL AND document_type = 'INV' THEN sequence_value ELSE NULL END");
            $table->unique('global_sequence_value', 'uq_document_global_invoice_sequence');
        });

        $lastNumber = max(
            (int) DB::table('document_numbers')->where('document_type', 'INV')->max('sequence_value'),
            (int) DB::table('sales_invoice_sequences')->max('last_number'),
        );
        foreach (DB::table('sales_invoices')->select('invoice_number')->cursor() as $invoice) {
            if (preg_match('/(?:^|[-])([0-9]{1,12})$/D', $invoice->invoice_number, $matches) === 1) {
                $lastNumber = max($lastNumber, (int) $matches[1]);
            }
        }
        if ($lastNumber >= 999999999999) {
            throw new LogicException('Existing invoice numbers exceed the supported global sequence.');
        }
        DB::table('document_number_sequences')->insertOrIgnore([
            'location_id' => null,
            'document_type' => 'INV',
            'global_scope' => 'INV',
            'location_code' => 'INV',
            'last_number' => $lastNumber,
        ]);
    }

    public function down(): void
    {
        throw new LogicException('Invoice number history and the global sequence must be preserved.');
    }
};
