<?php

namespace App\Domain\Catalog;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class AccessoryVariantResolver
{
    public function resolve(array $data, User $actor, string $prefix): ProductVariant
    {
        Gate::forUser($actor)->authorize('catalog.manage');
        $input = [];
        Arr::set($input, $prefix, $data);
        Validator::make($input, [$prefix.'.model_name' => 'required|string|max:180'])->validate();
        $name = trim($data['model_name']);
        $product = Product::where('product_type', 'ACCESSORY')->where('is_active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first()
            ?? Product::create(['product_type' => 'ACCESSORY', 'name' => $name, 'model' => $name, 'is_active' => true]);

        if (filled($data['category_name'] ?? null)) {
            $product->update(['category_id' => ProductCategories::resolve($data['category_name'], 'ACCESSORY')]);
        }

        return ProductVariant::where('product_id', $product->id)->where('is_active', true)->first()
            ?? ProductVariant::create(['product_id' => $product->id, 'sku' => 'ACC-'.Str::uuid(), 'is_active' => true, 'default_purchase_price' => $data['unit_cost'] ?? '0', 'default_selling_price' => filled($data['expected_selling_price'] ?? null) ? $data['expected_selling_price'] : null]);
    }
}
