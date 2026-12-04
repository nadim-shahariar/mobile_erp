<?php

namespace Tests\Feature\Inventory;

use App\Domain\Inventory\AccessoryStockService;
use App\Domain\Sales\SaleService;
use App\Enums\AccessoryMovementReason;
use App\Exceptions\InsufficientStockException;
use App\Livewire\Inventory\Accessories;
use App\Livewire\Inventory\AccessoryReceipt;
use App\Livewire\Pos\PosTerminal;
use App\Models\AccessoryStockBalance;
use App\Models\AccessoryStockMovement;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\Setting;
use App\Models\Supplier;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class AccessoryReceiptTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_batch_quick_view_receives_multiple_rows_and_filters_by_selected_stock_date_and_supplier(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->accessoryVariant();
        $page = Livewire::test(Accessories::class)->call('openBatch')->assertSet('batchOpen', true)->assertSee('Receive multiple accessories')->assertSee('Stock entry date');
        $form = Livewire::test(AccessoryReceipt::class)->assertSet('entryType', 'ACCESSORY')->assertDontSee('Phone / iPad (')->set('supplierName', 'Receipt supplier')->set('purchaseDate', '2026-11-10')
            ->set('lines.0.model_name', $variant->displayName())->set('lines.0.quantity', 2)->set('lines.0.unit_cost', '100')
            ->call('addLine')->set('lines.1.model_name', 'Receipt new cable')->set('lines.1.category_name', 'Cable')->set('lines.1.quantity', 5)->set('lines.1.unit_cost', '200')->set('lines.1.expected_selling_price', '400')
            ->set('paidAmount', '300')->call('save')->assertHasNoErrors()->assertDispatched('accessory-batch-saved')->assertNoRedirect();
        $purchase = Purchase::sole();
        $supplier = Supplier::sole();
        $this->assertSame('1200.00', $purchase->total);
        $this->assertSame('900.00', $purchase->due_amount);
        $this->assertSame('2026-11-10', $purchase->purchase_date->toDateString());
        $this->assertSame(7, (int) AccessoryStockBalance::sum('qty_on_hand'));
        $this->assertSame(2, AccessoryStockMovement::count());
        $page->dispatch('accessory-batch-saved', purchaseId: $purchase->id)->assertSet('batchOpen', false)->assertSee('Receipt new cable')
            ->set('receiptSupplier', (string) $supplier->id)->set('receiptFrom', '2026-11-10')->set('receiptTo', '2026-11-10')->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 7)->assertSee('2026-11-10')->assertSee('Receipt supplier');
        // Older receipts may have supplier only on their original purchase.
        AccessoryStockMovement::query()->update(['supplier_id' => null]);
        $page->set('receiptSupplier', 'none')->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 0)
            ->set('receiptSupplier', (string) $supplier->id)->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 7)
            ->set('receiptFrom', '2026-11-11')->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 0);
    }

    public function test_manual_history_date_uses_local_business_day_and_units_are_scoped(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->accessoryVariant();
        app(AccessoryStockService::class)->receive($this->unitTwo->id, $variant->id, 3, '100', AccessoryMovementReason::Opening, $owner);
        AccessoryStockMovement::sole()->forceFill(['created_at' => '2026-11-10 20:00:00'])->save();
        app(AccessoryStockService::class)->receive($this->unitOne->id, $variant->id, 9, '100', AccessoryMovementReason::Opening, $owner);
        Livewire::test(Accessories::class)->set('receiptFrom', '2026-11-11')->set('receiptTo', '2026-11-11')->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 3)->assertSee('2026-11-11')->set('receiptTo', '2026-11-10')->assertViewHas('receiptQuantity', fn ($qty) => (int) $qty === 0);
    }

    public function test_invalid_batch_is_atomic_and_receipt_form_rejects_phone_rows(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $form = Livewire::test(AccessoryReceipt::class)->set('supplierName', 'Do not save supplier')->set('lines.0.model_name', 'Do not save cable')->set('lines.0.unit_cost', '100')->call('addLine')->set('lines.1.quantity', 0)->call('save')->assertHasErrors();
        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, Supplier::count());
        $this->assertSame(0, ProductVariant::count());
        $form->set('lines.0.line_type', 'PHONE')->call('save')->assertHasErrors('lines.0.line_type');
        $cashier = $this->staff('cashier', [$this->unitTwo->id]);
        Livewire::actingAs($cashier)->test(Accessories::class)->call('openBatch')->assertForbidden();
    }

    public function test_negative_accessory_setting_lets_pos_oversell_and_next_receipt_resets_average(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $variant = $this->accessoryVariant();
        $stock = app(AccessoryStockService::class);
        $stock->receive($this->unitOne->id, $variant->id, 1, '1000', AccessoryMovementReason::Opening, $owner);
        $sale = fn () => app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'ACCESSORY', 'product_variant_id' => $variant->id, 'quantity' => 3, 'unit_price' => '2200']],
            'payments' => [['method' => 'CASH', 'amount' => '6600']],
        ], $owner);

        try {
            $sale();
            $this->fail('Overselling was allowed while the setting is off.');
        } catch (InsufficientStockException) {
        }

        Setting::put('policy.allow_negative_accessory_stock', true, 'policy');
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitOne);
        AccessoryStockBalance::where('product_variant_id', $variant->id)->update(['qty_on_hand' => 0]);
        Livewire::test(PosTerminal::class)->call('addAccessory', $variant->id)->assertHasNoErrors()->assertCount('lines', 1);
        AccessoryStockBalance::where('product_variant_id', $variant->id)->update(['qty_on_hand' => 1]);

        $sale();
        $this->assertSame(-2, (int) AccessoryStockBalance::where('product_variant_id', $variant->id)->value('qty_on_hand'));

        $balance = $stock->receive($this->unitOne->id, $variant->id, 5, '1200', AccessoryMovementReason::PurchaseReceipt, $owner);
        $this->assertSame(3, (int) $balance->qty_on_hand);
        $this->assertSame('1200.0000', (string) $balance->average_cost);
    }
}
