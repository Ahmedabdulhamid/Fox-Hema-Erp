<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_bills', function (Blueprint $table): void {
            $table->string('bill_number')->nullable()->change();
        });
    }

    public function down(): void
    {
        throw new LogicException('Supplier invoice references must remain optional for new bills.');
    }
};
