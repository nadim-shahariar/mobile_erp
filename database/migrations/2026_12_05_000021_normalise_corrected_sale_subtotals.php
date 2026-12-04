<?php

use App\Support\Money;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Invoices corrected before 2026-12-05 stored subtotal before line discounts,
 * while POS sales store it after line discounts. Profit reports allocate the
 * invoice discount using subtotal, so restore the POS meaning for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sales')->where('edit_count', '>', 0)->orderBy('id')->select('id')->chunkById(200, function ($sales): void {
            foreach ($sales as $sale) {
                $net = DB::table('sale_items')->where('sale_id', $sale->id)->pluck('line_total')
                    ->reduce(fn (Money $sum, $amount) => $sum->add((string) $amount), Money::zero());
                DB::table('sales')->where('id', $sale->id)->update(['subtotal' => $net->amount]);
            }
        });
    }

    public function down(): void
    {
        // Data fix only; the previous (inconsistent) values are not restored.
    }
};
