<?php

namespace Tests\Feature\Purchases;

use App\Domain\Purchases\PurchaseLotService;
use App\Livewire\Purchases\PurchaseLots;
use App\Models\Purchase;
use App\Models\PurchaseLot;
use App\Models\SerializedUnit;
use App\Models\StockTransfer;
use App\Models\Supplier;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class LotReceiptContinuityTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function lot($actor): PurchaseLot
    {
        $supplier = Supplier::create(['name' => 'Continuous lot supplier', 'type' => 'BUSINESS', 'is_active' => true]);

        return app(PurchaseLotService::class)->create($supplier->id, [['product_variant_id' => $this->phoneVariant()->id, 'unit_cost' => '10000', 'quantity' => 3]], '2026-11-29', null, $actor);
    }

    public function test_receiving_directly_into_another_unit_keeps_open_lot_and_pending_drafts(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $lot = $this->lot($owner);
        $lines = $lot->lines;
        [$first,$second,$third] = $lines->all();
        $form = Livewire::test(PurchaseLots::class)->call('openLot', $lot->id)->set('receiveUnitId', (string) $this->unitOne->id)->set('receiptPaymentStatus', 'PARTIAL')->set('paymentMethod', 'BKASH')
            ->set("receipt.$first->id.selected", true)->set("receipt.$first->id.imei", $this->validImei(2111))
            ->set("receipt.$second->id.imei", $this->validImei(2112))->set("receipt.$second->id.battery_health", 87)->set("receipt.$second->id.expected_selling_price", '17000')->set("receipt.$second->id.pending_reason", 'Keep this unfinished row')
            ->set('paidAmount', '3000');
        $key = $form->get('receiptKey');
        $scanModel = $form->get('scanVariantId');
        $form->call('receive')->assertHasNoErrors()->assertSet('lotId', $lot->id)->assertSet('receiveUnitId', (string) $this->unitOne->id)->assertSet('receiptPaymentStatus', 'PARTIAL')->assertSet('paymentMethod', 'BKASH')->assertSet('paidAmount', '0')->assertSet('scanVariantId', $scanModel)
            ->assertSet("receipt.$second->id.imei", $this->validImei(2112))->assertSet("receipt.$second->id.battery_health", 87)->assertSet("receipt.$second->id.expected_selling_price", '17000')->assertSet("receipt.$second->id.pending_reason", 'Keep this unfinished row')->assertDispatched('lot-receipt-saved')->assertSee($lot->lot_no)->assertSee('Pending');
        $this->assertNotSame($key, $form->get('receiptKey'));
        $this->assertArrayNotHasKey($first->id, $form->get('receipt'));
        $phone = SerializedUnit::sole();
        $this->assertSame($this->unitOne->id, $phone->current_unit_id);
        $this->assertTrue($phone->isSellable());
        $purchase = Purchase::sole();
        $this->assertSame($this->unitOne->id, $purchase->business_unit_id);
        $this->assertSame('7000.00', $purchase->due_amount);
        $this->assertSame(0, StockTransfer::count());
        $this->assertSame($this->unitTwo->id, $lot->refresh()->business_unit_id);
        $form->set("receipt.$second->id.selected", true)->set('paidAmount', '2000')->call('receive')->assertHasNoErrors()->assertSet('lotId', $lot->id)->assertSet('receiveUnitId', (string) $this->unitOne->id)->assertCount('receipt', 1)->assertSet('receiptPaymentStatus', 'PARTIAL');
        $this->assertSame(2, SerializedUnit::where('current_unit_id', $this->unitOne->id)->count());
        $this->assertSame(2, Purchase::count());
        $this->assertSame('87', (string) SerializedUnit::where('primary_imei', $this->validImei(2112))->sole()->battery_health);
    }

    public function test_invalid_destination_and_invalid_imei_do_not_close_or_receive_the_lot(): void
    {
        $actor = $this->staff('manager', [$this->unitTwo->id]);
        $this->actingAs($actor);
        app(UnitContext::class)->set($actor, $this->unitTwo);
        $lot = $this->lot($actor);
        $first = $lot->lines->first();
        $form = Livewire::test(PurchaseLots::class)->call('openLot', $lot->id)->set('receiveUnitId', (string) $this->unitOne->id)->set("receipt.$first->id.selected", true)->set("receipt.$first->id.imei", $this->validImei(2115))->call('receive')->assertHasErrors('receiveUnitId')->assertSet('lotId', $lot->id);
        $this->assertSame(0, Purchase::count());
        $this->assertSame(0, SerializedUnit::count());
        $form->set('receiveUnitId', (string) $this->unitTwo->id)->set("receipt.$first->id.imei", '123')->call('receive')->assertHasErrors()->assertSet('lotId', $lot->id)->assertSet("receipt.$first->id.selected", true);
        $this->assertSame(3, $lot->lines()->where('status', 'PENDING')->count());
    }
}
