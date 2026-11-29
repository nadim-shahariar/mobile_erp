<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_lot_lines', fn (Blueprint $t) => $t->decimal('expected_selling_price', 18, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('purchase_lot_lines', fn (Blueprint $t) => $t->dropColumn('expected_selling_price'));
    }
};
