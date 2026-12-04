<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Customer-facing "buying price" a shop may show while negotiating.
        // Never used for cost basis, COGS, supplier payable or any journal.
        if (! Schema::hasColumn('serialized_units', 'display_buy_price')) {
            Schema::table('serialized_units', fn (Blueprint $table) => $table->decimal('display_buy_price', 18, 2)->nullable());
        }
        if (! Schema::hasColumn('product_variants', 'display_buy_price')) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->decimal('display_buy_price', 18, 2)->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('serialized_units', 'display_buy_price')) {
            Schema::table('serialized_units', fn (Blueprint $table) => $table->dropColumn('display_buy_price'));
        }
        if (Schema::hasColumn('product_variants', 'display_buy_price')) {
            Schema::table('product_variants', fn (Blueprint $table) => $table->dropColumn('display_buy_price'));
        }
    }
};
