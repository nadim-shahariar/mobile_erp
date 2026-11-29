<?php

namespace App\Http\Controllers;

use App\Models\ProductVariant;
use App\Models\SerializedUnit;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Picqer\Barcode\BarcodeGeneratorSVG;

class ProductLabelController extends Controller
{
    public const FIELDS = ['barcode' => 'Barcode', 'identifier' => 'IMEI / SKU', 'model' => 'Model number', 'price' => 'Sale price', 'battery' => 'Battery health', 'kit' => 'Box / kit', 'cycle' => 'Battery cycle', 'storage' => 'Storage / RAM', 'colour' => 'Colour', 'country' => 'Country variant'];

    public function __invoke(Request $request)
    {
        $data = $request->validate(['phones' => 'nullable|array|max:100', 'phones.*' => 'integer|distinct', 'accessories' => 'nullable|array|max:100', 'accessories.*' => 'integer|distinct', 'fields' => 'required|array|min:1|max:10', 'fields.*' => ['distinct', Rule::in(array_keys(self::FIELDS))], 'copies' => 'required|integer|min:1|max:50', 'width' => 'required|integer|min:40|max:100', 'height' => 'required|integer|min:30|max:100']);
        $labels = [];
        $generator = new BarcodeGeneratorSVG;
        foreach ($data['phones'] ?? [] as $id) {
            $phone = SerializedUnit::with('variant.product.brand')->findOrFail($id);
            $this->authorize('view', $phone);
            $variant = $phone->variant;
            $labels[] = ['name' => trim(($variant?->product?->brand?->name ?? '').' '.($variant?->product?->name ?? 'Phone')), 'identifier' => $phone->primaryIdentifier(), 'model' => $variant?->product?->model ?: $variant?->product?->name, 'price' => $phone->expected_selling_price ?? $variant?->default_selling_price, 'battery' => $phone->battery_health === null ? null : $phone->battery_health.'%', 'kit' => $phone->box_kit, 'cycle' => $phone->cycle_count, 'storage' => trim(($variant?->storage ?? '').' '.($variant?->ram ?? '')), 'colour' => $variant?->color, 'country' => $variant?->country];
        }
        foreach ($data['accessories'] ?? [] as $id) {
            $variant = ProductVariant::with('product.brand')->whereHas('product', fn ($q) => $q->where('product_type', 'ACCESSORY'))->findOrFail($id);
            abort_unless(auth()->user()->accessibleUnitIds() !== [], 403);
            $labels[] = ['name' => $variant->displayName(), 'identifier' => $variant->sku, 'model' => $variant->product->model ?: $variant->product->name, 'price' => $variant->default_selling_price];
        }
        abort_if(! $labels, 422, 'Select at least one product.');
        abort_if(count($labels) * (int) $data['copies'] > 200, 422, 'Print up to 200 labels at a time.');
        foreach ($labels as &$label) {
            $identifier = (string) $label['identifier'];
            abort_unless($identifier !== '' && preg_match('/^[\x20-\x7E]{1,120}$/D', $identifier), 422, 'The barcode requires a printable ASCII IMEI / SKU (up to 120 characters). Edit the product SKU before printing.');
            $label['barcode'] = $generator->getBarcode($identifier, $generator::TYPE_CODE_128, 2, 45);
        }
        unset($label);

        return response()->view('labels.products', compact('labels', 'data'))->header('Cache-Control', 'private, no-store');
    }
}
