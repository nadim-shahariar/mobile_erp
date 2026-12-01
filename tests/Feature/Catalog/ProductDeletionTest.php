<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Domain\Catalog\ProductDeletionService;
use App\Enums\ProductType;
use App\Exceptions\DomainRuleViolationException;
use App\Livewire\Catalog\ProductIndex;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class ProductDeletionTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function unusedProduct(string $name): Product
    {
        $brand = Brand::firstOrCreate(['slug' => 'unused-brand'], ['name' => 'Unused Brand']);
        $product = Product::create([
            'product_type' => ProductType::Accessory,
            'brand_id' => $brand->id,
            'name' => $name,
            'is_active' => true,
        ]);
        ProductVariant::create([
            'product_id' => $product->id,
            'sku' => 'ACC-'.strtoupper(str_replace(' ', '-', $name)),
            'is_active' => true,
        ]);

        return $product;
    }

    public function test_unused_product_can_be_deleted_from_catalog(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $product = $this->unusedProduct('Unused Charger');

        Livewire::actingAs($owner)
            ->test(ProductIndex::class)
            ->call('deleteProduct', $product->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        $this->assertDatabaseMissing('product_variants', ['product_id' => $product->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'catalog.product_deleted', 'auditable_id' => $product->id]);
    }

    public function test_used_product_cannot_be_deleted_and_remains_in_catalog(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $variant = $this->phoneVariant();
        $product = $variant->product;
        $this->addPhoneToStock($owner, $this->unitOne, $variant, $this->validImei(2301));

        $this->expectException(DomainRuleViolationException::class);
        app(ProductDeletionService::class)->delete($product, $owner);
    }

    public function test_bulk_delete_removes_unused_products_only(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $first = $this->unusedProduct('Unused One');
        $second = $this->unusedProduct('Unused Two');
        $used = $this->phoneVariant()->product;
        $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2302));

        Livewire::actingAs($owner)
            ->test(ProductIndex::class)
            ->set('selectedProductIds', [(string) $first->id, (string) $second->id, (string) $used->id])
            ->call('deleteSelectedProducts');

        $this->assertDatabaseMissing('products', ['id' => $first->id]);
        $this->assertDatabaseMissing('products', ['id' => $second->id]);
        $this->assertDatabaseHas('products', ['id' => $used->id]);
    }
}
