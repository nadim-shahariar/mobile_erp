<?php

namespace App\Domain\Catalog;

use App\Enums\ProductType;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class PhoneVariantResolver
{
    public function resolve(array $data, User $actor, string $prefix = 'model'): ProductVariant
    {
        if (! ($data['new_model'] ?? false) && ! empty($data['product_variant_id'])) {
            return ProductVariant::where('is_active', true)->whereHas('product', fn ($q) => $q->where('product_type', 'PHONE'))->findOrFail($data['product_variant_id']);
        }
        if (! ($data['new_model'] ?? false)) {
            throw ValidationException::withMessages([$prefix.'.product_variant_id' => 'Choose an existing model or type a new model.']);
        }
        Gate::forUser($actor)->authorize('catalog.manage');
        $fields = ['brand_name' => 'required|string|max:100', 'model_name' => 'required|string|max:180', 'storage' => 'nullable|string|max:50', 'ram' => 'nullable|string|max:50', 'color' => 'nullable|string|max:80', 'country' => 'nullable|string|max:80'];
        $input = [];
        Arr::set($input, $prefix, $data);
        Validator::make($input, collect($fields)->mapWithKeys(fn ($rules, $key) => [$prefix.'.'.$key => $rules])->all())->validate();

        return DB::transaction(function () use ($data, $actor) {
            $brandName = trim($data['brand_name']);
            $modelName = trim($data['model_name']);
            $brand = Brand::whereRaw('LOWER(name) = ?', [mb_strtolower($brandName)])->first() ?? Brand::create(['name' => $brandName, 'slug' => Str::slug($brandName).'-'.Str::lower(Str::random(8)), 'is_active' => true]);
            $product = Product::phones()->where('brand_id', $brand->id)->where('is_active', true)->whereRaw('LOWER(name) = ?', [mb_strtolower($modelName)])->first() ?? Product::create(['product_type' => ProductType::Phone, 'brand_id' => $brand->id, 'name' => $modelName, 'model' => $modelName, 'is_active' => true]);
            if (filled($data['category_name'] ?? null)) {
                $product->update(['category_id' => ProductCategories::resolve($data['category_name'], 'PHONE')]);
            }
            $spec = [];
            foreach (['storage', 'ram', 'color', 'country'] as $field) {
                $spec[$field] = trim($data[$field] ?? '') ?: null;
            }

            $variant = ProductVariant::firstOrCreate(['product_id' => $product->id, 'is_active' => true, ...$spec], ['sku' => 'PHONE-'.Str::uuid(), 'default_purchase_price' => $data['unit_cost'] ?? '0', 'default_selling_price' => ($data['expected_selling_price'] ?? '') === '' ? null : $data['expected_selling_price']]);
            if ($variant->wasRecentlyCreated) {
                AuditLogger::record('catalog.phone_variant_created', $variant, [], ['model' => $modelName, 'brand' => $brandName, 'specifications' => $spec], null, null, $actor);
            }

            return $variant;
        });
    }
}
