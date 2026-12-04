<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domain\Accounting\ChartOfAccounts;
use App\Livewire\Inventory\QuickStockEntry;
use App\Livewire\Pos\PosTerminal;
use App\Models\JournalLine;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\SerializedUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class StockSupplierBillTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function productEntry($owner)
    {
        return Livewire::actingAs($owner)->test(QuickStockEntry::class, ['entryMode' => 'product', 'receivingUnit' => (string) $this->unitOne->id]);
    }

    private function fillProduct($component, string $sku, string $supplier, string $buy, string $qty, ?string $display = null)
    {
        $key = array_key_last($component->get('productRows'));
        $component->set("productRows.{$key}.productName", 'Item '.$sku)->set("productRows.{$key}.productSku", $sku)
            ->set("productRows.{$key}.productSupplier", $supplier)->set("productRows.{$key}.productBuyingPrice", $buy)
            ->set("productRows.{$key}.productSellingPrice", '999')->set("productRows.{$key}.productStock", $qty);
        if ($display !== null) {
            $component->set("productRows.{$key}.productDisplayPrice", $display);
        }

        return $component;
    }

    public function test_popup_totals_each_supplier_at_actual_cost_and_records_paid_partial_and_skip(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $entry = $this->productEntry($owner);
        $this->fillProduct($entry, 'SKU-A1', 'Alpha Traders', '100', '3', '150');
        $entry->call('addLine');
        $this->fillProduct($entry, 'SKU-A2', 'alpha traders', '50', '2');
        $entry->call('addLine');
        $this->fillProduct($entry, 'SKU-B1', 'Beta Supply', '200', '1');
        $entry->call('addLine');
        $this->fillProduct($entry, 'SKU-C1', 'Gamma Ltd', '40', '5');
        $entry->call('saveRows')->assertHasNoErrors()->assertSee('Supplier payment for this stock');

        $bills = collect($entry->get('supplierBills'));
        $this->assertCount(3, $bills);
        $this->assertSame('400.00', $bills->firstWhere('name', 'Alpha Traders')['total']); // 3×100 + 2×50, never the display price
        $this->assertSame('200.00', $bills->firstWhere('name', 'Beta Supply')['total']);
        $alphaKey = $bills->search(fn ($bill) => $bill['name'] === 'Alpha Traders');
        $betaKey = $bills->search(fn ($bill) => $bill['name'] === 'Beta Supply');
        $gammaKey = $bills->search(fn ($bill) => $bill['name'] === 'Gamma Ltd');

        $entry->set("supplierSettlement.{$alphaKey}.mode", 'partial')->set("supplierSettlement.{$alphaKey}.amount", '150')
            ->set("supplierSettlement.{$alphaKey}.method", 'BKASH')
            ->set("supplierSettlement.{$betaKey}.mode", 'paid')
            ->set("supplierSettlement.{$gammaKey}.mode", 'skip')
            ->call('confirmSupplierPayment')->assertHasNoErrors()->assertSet('supplierBills', []);

        $alpha = Purchase::whereHas('supplier', fn ($q) => $q->where('name', 'Alpha Traders'))->sole();
        $this->assertSame(['400.00', '150.00', '250.00', 'RECEIVED'], [(string) $alpha->total, (string) $alpha->paid_amount, (string) $alpha->due_amount, $alpha->status->value]);
        $beta = Purchase::whereHas('supplier', fn ($q) => $q->where('name', 'Beta Supply'))->sole();
        $this->assertSame(['200.00', '0.00'], [(string) $beta->paid_amount, (string) $beta->due_amount]);
        $this->assertSame(2, Purchase::count(), 'Skipped supplier gets no bill');

        $payable = app(ChartOfAccounts::class)->supplierPayable();
        $this->assertSame('250.00', number_format((float) JournalLine::where('account_id', $payable->id)->sum('credit'), 2, '.', ''));
        $this->assertSame('100.00', (string) ProductVariant::where('sku', 'SKU-A1')->sole()->default_purchase_price);
        $this->assertSame('150.00', (string) ProductVariant::where('sku', 'SKU-A1')->sole()->display_buy_price);
    }

    public function test_skip_all_records_nothing_and_unpaid_puts_full_amount_due(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $entry = $this->fillProduct($this->productEntry($owner), 'SKU-S1', 'Skip Co', '10', '2');
        $entry->call('saveRows')->assertHasNoErrors()->call('skipSupplierPayment')->assertSet('supplierBills', []);
        $this->assertSame(0, Purchase::count());

        $entry = $this->fillProduct($this->productEntry($owner), 'SKU-D1', 'Due Co', '30', '2');
        $entry->call('saveRows');
        $key = array_key_first($entry->get('supplierBills'));
        $entry->set("supplierSettlement.{$key}.mode", 'due')->call('confirmSupplierPayment')->assertHasNoErrors();
        $this->assertSame('60.00', (string) Purchase::sole()->due_amount);
    }

    public function test_partial_amount_cannot_exceed_total_and_bill_amounts_cannot_be_tampered(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $entry = $this->fillProduct($this->productEntry($owner), 'SKU-P1', 'Part Co', '100', '1');
        $entry->call('saveRows');
        $key = array_key_first($entry->get('supplierBills'));
        $entry->set("supplierSettlement.{$key}.mode", 'partial')->set("supplierSettlement.{$key}.amount", '500')
            ->call('confirmSupplierPayment')->assertHasErrors("supplierSettlement.{$key}.amount");
        $this->assertSame(0, Purchase::count());

        $this->expectException(CannotUpdateLockedPropertyException::class);
        $entry->set("supplierBills.{$key}.total", '1.00');
    }

    public function test_no_popup_without_supplier_and_phone_display_price_prefills_pos_only(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $this->fillProduct($this->productEntry($owner), 'SKU-N1', '', '10', '1')->call('saveRows')->assertSet('supplierBills', []);

        $variant = $this->phoneVariant();
        $entry = Livewire::actingAs($owner)->test(QuickStockEntry::class, ['entryMode' => 'phone', 'receivingUnit' => (string) $this->unitOne->id]);
        $key = array_key_first($entry->get('phoneRows'));
        $entry->set("phoneRows.{$key}.brandName", $variant->product->brand->name)->set("phoneRows.{$key}.modelName", $variant->product->name)
            ->set("phoneRows.{$key}.primaryImei", $this->validImei(961))->set("phoneRows.{$key}.acquisitionCost", '20000')
            ->set("phoneRows.{$key}.displayBuyPrice", '23000')->set("phoneRows.{$key}.expectedSellingPrice", '25000')
            ->set("phoneRows.{$key}.buyingParty", 'Phone Wholesale')->call('saveRows')->assertHasNoErrors();
        $this->assertSame('20000.00', collect($entry->get('supplierBills'))->first()['total']);

        $unit = SerializedUnit::sole();
        $this->assertSame('23000.00', (string) $unit->display_buy_price);
        $this->assertSame('20000.00', (string) $unit->activeCycle->effective_cost_basis);
        Livewire::actingAs($owner)->test(PosTerminal::class)->call('addPhone', $unit->id)->assertSet('lines.0.reference_buy_price', '23000.00');
    }

    public function test_staff_without_purchase_approval_gets_no_popup_and_cannot_record_bills(): void
    {
        $staff = $this->staff('staff', [$this->unitOne->id]);
        $this->assertFalse($staff->can('purchase.approve'));
        $this->fillProduct(Livewire::actingAs($staff)->test(QuickStockEntry::class, ['entryMode' => 'product', 'receivingUnit' => (string) $this->unitOne->id]), 'SKU-M1', 'Mgr Co', '10', '1')
            ->call('saveRows')->assertHasNoErrors()->assertSet('supplierBills', [])->call('confirmSupplierPayment')->assertForbidden();
        $this->assertSame(0, Purchase::count());
    }
}
