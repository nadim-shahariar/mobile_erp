<?php

declare(strict_types=1);

namespace App\Domain\Catalog;

use App\Exceptions\DomainRuleViolationException;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/** Deletes an unused catalog product; any stock/sales/purchase history blocks it. */
final class ProductDeletionService
{
    public function reason(Product $product): ?string
    {
        $variantIds = ProductVariant::query()->where('product_id', $product->getKey())->pluck('id')->all();

        if ($variantIds === []) {
            return null;
        }

        foreach ([
            ['serialized_units', 'product_variant_id'],
            ['purchase_lines', 'product_variant_id'],
            ['sale_items', 'product_variant_id'],
            ['stock_transfer_lines', 'product_variant_id'],
            ['accessory_stock_balances', 'product_variant_id'],
            ['accessory_stock_movements', 'product_variant_id'],
            ['purchase_lot_lines', 'product_variant_id'],
            ['exchanges', 'product_variant_id'],
        ] as [$table, $column]) {
            if (DB::table($table)->whereIn($column, $variantIds)->exists()) {
                return 'This product is used by stock, a purchase, a sale or another document and cannot be deleted. Mark it inactive instead.';
            }
        }

        return null;
    }

    public function delete(Product $product, User $actor): void
    {
        Gate::forUser($actor)->authorize('delete', $product);

        DB::transaction(function () use ($product, $actor): void {
            $locked = Product::query()->whereKey($product->getKey())->lockForUpdate()->firstOrFail();

            if (($reason = $this->reason($locked)) !== null) {
                throw DomainRuleViolationException::message($reason, ['delete' => $reason]);
            }

            $old = $locked->only(['product_type', 'name', 'model', 'sku', 'brand_id']);
            $old['variants'] = ProductVariant::query()->where('product_id', $locked->getKey())->pluck('sku')->all();

            AuditLogger::record('catalog.product_deleted', $locked, $old, [], 'Unused catalog product deleted', null, $actor);
            $locked->delete();
        });
    }
}
