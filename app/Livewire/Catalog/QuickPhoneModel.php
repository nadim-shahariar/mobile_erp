<?php

namespace App\Livewire\Catalog;

use App\Domain\Catalog\PhoneVariantResolver;
use App\Models\Brand;
use App\Models\Product;
use Livewire\Component;

class QuickPhoneModel extends Component
{
    public bool $open = false;

    public array $model = ['category_name' => 'Phone', 'new_model' => true, 'brand_name' => '', 'model_name' => '', 'storage' => '', 'ram' => '', 'color' => '', 'country' => '', 'unit_cost' => '0', 'expected_selling_price' => ''];

    public function show(): void
    {
        $this->authorize('catalog.manage');
        $this->reset('model');
        $this->open = true;
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->authorize('catalog.manage');
        $this->validate(['model.unit_cost' => 'required|numeric|min:0|max:999999999', 'model.expected_selling_price' => 'nullable|numeric|min:0|max:999999999']);
        $variant = app(PhoneVariantResolver::class)->resolve($this->model, auth()->user(), 'model');
        $this->open = false;
        $this->dispatch('catalog-model-added', variantId: $variant->id);
        session()->flash('modelSuccess', 'Model saved. It is now available in model suggestions and selections.');
    }

    public function render()
    {
        $this->authorize('catalog.manage');

        return view('livewire.catalog.quick-phone-model', ['brands' => Brand::orderBy('name')->pluck('name'), 'models' => Product::phones()->where('is_active', true)->pluck('name')->unique()]);
    }
}
