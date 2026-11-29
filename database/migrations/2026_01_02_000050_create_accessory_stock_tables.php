<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL keeps the table when a later index statement fails. Resume safely.
        if (! Schema::hasTable('accessory_stock_balances')) {
            Schema::create('accessory_stock_balances', function (Blueprint $table) {
                $table->id();
                $table->foreignId('business_unit_id')->constrained()->restrictOnDelete();
                $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
                $table->integer('qty_on_hand')->default(0);
                $table->integer('qty_reserved')->default(0);
                $table->decimal('average_cost', 18, 4)->default(0);
                $table->unsignedBigInteger('version')->default(0);
                $table->timestamps();

            });
        }

        if (! Schema::hasIndex('accessory_stock_balances', ['business_unit_id', 'product_variant_id'], 'unique')) {
            Schema::table('accessory_stock_balances', fn (Blueprint $table) => $table->unique(['business_unit_id', 'product_variant_id'], 'asb_unit_variant_unique'));
        }
        if (! Schema::hasIndex('accessory_stock_balances', ['product_variant_id', 'business_unit_id'])) {
            Schema::table('accessory_stock_balances', fn (Blueprint $table) => $table->index(['product_variant_id', 'business_unit_id'], 'asb_variant_unit_idx'));
        }

        Schema::create('accessory_stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_unit_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_variant_id')->constrained()->restrictOnDelete();
            $table->integer('quantity_delta');
            $table->string('reason', 32);
            $table->decimal('unit_cost', 18, 4)->nullable();
            $table->integer('balance_after');
            $table->string('source_type')->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('note')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['product_variant_id', 'business_unit_id', 'created_at'], 'asm_variant_unit_time_idx');
            $table->index(['source_type', 'source_id']);
            $table->index(['reason', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accessory_stock_movements');
        Schema::dropIfExists('accessory_stock_balances');
    }
};
