<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Domain\Inventory\AccessoryStockService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SaleVoidService;
use App\Enums\AccessoryMovementReason;
use App\Enums\Custody;
use App\Enums\SaleStatus;
use App\Livewire\Sales\SalesIndex;
use App\Models\AccessoryStockBalance;
use App\Models\Customer;
use App\Models\InventoryCycle;
use App\Models\JournalEntry;
use App\Models\Purchase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class InvoiceVoidTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_delete_voids_invoice_restores_phone_and_accessory_and_reverses_journals(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Void Customer', 'phone' => '01700000201', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2601), '50000');
        $accessory = $this->accessoryVariant();
        app(AccessoryStockService::class)->receive($this->unitOne->id, $accessory->id, 2, '1000', AccessoryMovementReason::AdjustmentIn, $owner, null, 'Initial stock');

        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [
                ['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000'],
                ['line_type' => 'ACCESSORY', 'product_variant_id' => $accessory->id, 'quantity' => 1, 'unit_price' => '2200'],
            ],
            'payments' => [['method' => 'CASH', 'amount' => '62200']],
        ], $owner);

        $journals = JournalEntry::count();
        $this->actingAs($owner)->get(route('invoices.show', $sale))->assertOk()->assertSee('Edit invoice')->assertSee('Delete / void');

        Livewire::actingAs($owner)->test(SalesIndex::class)
            ->assertSee('Edit')
            ->assertSee('Delete')
            ->call('deleteSale', $sale->id)
            ->assertHasNoErrors()
            ->assertDontSeeHtml('wire:key="sale-'.$sale->id.'"')
            ->set('showVoided', true)
            ->assertSee($sale->invoice_no);

        $sale->refresh();
        $this->assertSame(SaleStatus::Voided, $sale->status);
        $this->assertSame(Custody::InUnit, $phone->refresh()->current_custody);
        $this->assertSame($this->unitOne->id, $phone->current_unit_id);
        $this->assertTrue($phone->isSellable());
        $this->assertNull($phone->activeCycle->closed_at);
        $this->assertSame(1, InventoryCycle::where('serialized_unit_id', $phone->id)->count());
        $this->assertSame(2, (int) AccessoryStockBalance::where('product_variant_id', $accessory->id)->sum('qty_on_hand'));
        $this->assertSame($journals + 1, JournalEntry::count());
        $this->assertEqualsWithDelta(0.0, JournalEntry::all()->sum(fn (JournalEntry $entry) => abs((float) $entry->totalDebit() - (float) $entry->totalCredit())), 0.001);
        $this->assertDatabaseHas('audit_logs', ['event' => 'sale.voided', 'auditable_id' => $sale->id]);
        $this->assertSame(0, Purchase::count());
    }

    public function test_due_schedule_invoice_can_be_voided_without_a_customer_collection(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Void Due Customer', 'phone' => '01700000203', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2604), '50000');
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [],
            'repayment_plan' => ['type' => 'DUE', 'first_date' => now()->addMonth()->toDateString()],
        ], $owner);

        $this->actingAs($owner)->get(route('invoices.show', $sale))->assertOk()->assertSee('Edit invoice')->assertSee('Delete / void');
        app(SaleVoidService::class)->void($sale, $owner, 'Test void');

        $this->assertSame(SaleStatus::Voided, $sale->refresh()->status);
        $this->assertTrue($phone->refresh()->isSellable());
        $this->assertSame('0.00', $sale->due_total);
    }

    public function test_cashier_cannot_delete_an_invoice(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $cashier = $this->staff('cashier', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2602));
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [['method' => 'CASH', 'amount' => '60000']],
        ], $owner);

        Livewire::actingAs($cashier)->test(SalesIndex::class)->call('deleteSale', $sale->id)->assertForbidden();
        $this->assertSame(SaleStatus::Posted, $sale->refresh()->status);
    }

    public function test_installment_invoice_cannot_be_voided_from_this_flow(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Installment Void', 'phone' => '01700000202', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2603));
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [],
            'repayment_plan' => ['type' => 'INSTALLMENT', 'first_date' => now()->addMonth()->toDateString(), 'monthly_amount' => '10000'],
        ], $owner);

        Livewire::actingAs($owner)->test(SalesIndex::class)->call('deleteSale', $sale->id)->assertHasErrors('delete');
        $this->assertSame(SaleStatus::Posted, $sale->refresh()->status);
        $this->assertSame(Custody::WithCustomer, $phone->refresh()->current_custody);
    }
}
