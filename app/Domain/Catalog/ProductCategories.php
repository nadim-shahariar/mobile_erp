<?php

namespace App\Domain\Catalog;

use App\Models\Category;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class ProductCategories
{
    public static function options(string $type): array
    {
        $defaults = $type === 'PHONE' ? ['Phone', 'iPad', 'Tablet'] : ['Charger', 'Cable', 'Screen protector', 'Camera ring', 'Cover', 'Earphones', 'Headphones', 'Power bank', 'Adapter', 'Smartwatch', 'Speaker', 'Other accessories'];

        return collect($defaults)->merge(Category::where('product_type', $type)->where('is_active', true)->pluck('name'))->unique()->values()->all();
    }

    public static function resolve(?string $name, string $type): ?int
    {
        if (! filled($name)) {
            return null;
        }
        Validator::make(['category' => $name], ['category' => 'required|string|max:100'])->validate();
        $name = trim($name);

        return (Category::where('product_type', $type)->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first() ?? Category::create(['name' => $name, 'product_type' => $type, 'slug' => Str::slug($type.'-'.$name).'-'.Str::lower(Str::random(8)), 'is_active' => true]))->id;
    }
}
