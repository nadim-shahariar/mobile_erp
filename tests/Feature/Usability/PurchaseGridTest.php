<?php

namespace Tests\Feature\Usability;

use App\Livewire\Purchases\PurchaseForm;
use App\Models\AccessoryStockBalance;
use App\Models\AccessoryStockMovement;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\SerializedUnit;
use App\Models\Supplier;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class PurchaseGridTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_mobile_rows_duplicate_totals_and_supplier_partial_due(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->phoneVariant();
        $form = Livewire::test(PurchaseForm::class)->set('supplierName', 'Mobile supplier')
            ->set('lines.0.model_name', $variant->displayName())->assertSet('lines.0.product_variant_id', (string) $variant->id)
            ->set('lines.0.imei_1', $this->validImei(1881))->set('lines.0.unit_cost', '10000')->set('lines.0.expected_selling_price', '14000')
            ->call('duplicateLine', 0)->assertSet('lines.1.imei_1', '')->set('lines.1.imei_1', $this->validImei(1882))->set('lines.1.unit_cost', '12000')
            ->set('paidAmount', '7000')->assertSee('22,000.00')->assertSee('15,000.00')->call('save')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $this->assertSame('RECEIVED', $purchase->status->value);
        $this->assertSame('22000.00', $purchase->total);
        $this->assertSame('15000.00', $purchase->due_amount);
        $this->assertSame('Mobile supplier', $purchase->supplier->name);
        $this->assertSame(2, SerializedUnit::count());
        $this->assertSame(1, JournalEntry::count());
        $this->assertNull(SerializedUnit::first()->battery_health);
    }

    public function test_product_mode_removes_blank_mobile_row_and_saves_new_product_with_supplier_due(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        Livewire::test(PurchaseForm::class)->set('entryType', 'ACCESSORY')->assertCount('lines', 1)->assertSet('lines.0.line_type', 'ACCESSORY')
            ->set('supplierName', 'Cable supplier')->set('lines.0.category_name', 'Cable')->set('lines.0.model_name', 'New braided cable')->set('lines.0.quantity', 10)->set('lines.0.unit_cost', '200')->set('lines.0.expected_selling_price', '400')
            ->set('paidAmount', '500')->call('save')->assertHasNoErrors();
        $purchase = Purchase::sole();
        $variant = ProductVariant::sole();
        $this->assertSame('2000.00', $purchase->total);
        $this->assertSame('1500.00', $purchase->due_amount);
        $this->assertSame('Cable', $variant->product->category->name);
        $this->assertSame('400.00', $variant->default_selling_price);
        $this->assertSame(10, AccessoryStockBalance::sole()->qty_on_hand);
        $this->assertSame(0, SerializedUnit::count());
        $this->assertSame($purchase->supplier_id, AccessoryStockMovement::sole()->supplier_id);
    }

    public function test_new_phone_model_saved_once_for_multiple_rows_and_invalid_payment_rolls_back(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $form = Livewire::test(PurchaseForm::class)->set('supplierName', 'Fresh supplier')->set('lines.0.model_name', 'Fresh model')->set('lines.0.category_name', 'iPad')->set('lines.0.brand_name', 'Fresh brand')->set('lines.0.storage', '256GB')->set('lines.0.unit_cost', '5000')->set('lines.0.imei_1', $this->validImei(1883))
            ->call('duplicateLine', 0)->set('lines.1.imei_1', $this->validImei(1884))->set('paidAmount', '11000')->call('save')->assertHasErrors();
        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, Supplier::count());
        $form->set('paidAmount', '10000')->call('save')->assertHasNoErrors();
        $this->assertSame(1, Product::count());
        $this->assertSame('iPad', Product::sole()->category->name);
        $this->assertSame(1, ProductVariant::count());
        $this->assertSame(2, SerializedUnit::count());
        $this->assertSame('0.00', Purchase::sole()->due_amount);
    }

    public function test_invalid_imei_rolls_back_supplier_model_draft_and_stock(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        Livewire::test(PurchaseForm::class)->set('supplierName', 'Rollback supplier')->set('lines.0.model_name', 'Rollback phone')->set('lines.0.brand_name', 'Test')->set('lines.0.unit_cost', '5000')->set('lines.0.imei_1', '123')->call('save')->assertHasErrors();
        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, Product::count());
        $this->assertSame(0, Supplier::count());
    }
}
