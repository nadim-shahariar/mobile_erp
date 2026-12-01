<?php

namespace Tests\Feature\Inventory;

use App\Domain\Catalog\ProductCategories;
use App\Livewire\Catalog\ProductIndex;
use App\Livewire\Inventory\Accessories;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class ProductCategoryTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    public function test_accessory_category_and_simple_stock_item_hide_phone_specifications(): void
    {
        $this->bootErp();
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $screen = Livewire::test(ProductIndex::class)->call('openProductModal')->set('productType', 'ACCESSORY')->set('name', 'USB charger')->set('newCategory', 'Charger')->call('saveProduct')->assertHasNoErrors();
        $product = Product::sole();
        $this->assertSame('Charger', $product->category->name);
        $this->assertSame(1, $product->variants()->count());
        $screen->call('openVariantModal', $product->id)->assertSee('Accessory stock item')->assertDontSee('>Storage</label>', false)->assertDontSee('>RAM</label>', false);
        Livewire::test(Accessories::class)->call('editProduct', ProductVariant::sole()->id)->set('categoryName', 'Camera ring')->set('productName', 'Camera ring for iPhone')->set('salePrice', '150')->call('save')->assertHasNoErrors()->set('categoryFilter', 'Camera ring')->assertSee('Camera ring for iPhone')->set('categoryFilter', 'Charger')->assertDontSee('Camera ring for iPhone');
        $this->assertNotSame(ProductCategories::resolve('Cable', 'ACCESSORY'), ProductCategories::resolve('Cable', 'PHONE'));
    }
}
