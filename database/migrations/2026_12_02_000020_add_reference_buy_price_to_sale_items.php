<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            // Customer-facing reference only. It is never used for COGS,
            // supplier payable, inventory valuation or a purchase posting.
            $table->decimal('reference_buy_price', 18, 2)->nullable()->after('unit_cost');
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('reference_buy_price'));
    }
};
