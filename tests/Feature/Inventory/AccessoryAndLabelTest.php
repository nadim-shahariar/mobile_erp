<?php

namespace Tests\Feature\Inventory;

use App\Domain\Inventory\AccessoryStockService;
use App\Livewire\Inventory\Accessories;
use App\Livewire\Pos\PosTerminal;
use App\Models\AccessoryStockBalance;
use App\Models\AccessoryStockMovement;
use App\Models\JournalEntry;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class AccessoryAndLabelTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_accessory_add_remove_count_and_edit_keep_ledger_history(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->accessoryVariant();
        $screen = Livewire::test(Accessories::class)->call('openStock', $variant->id)->set('quantity', '10')->set('cost', '100')->set('note', 'Opening shelf count')->call('save')->assertHasNoErrors()->assertSet('variantId', null);
        $balance = AccessoryStockBalance::sole();
        $this->assertSame(10, $balance->qty_on_hand);
        $this->assertSame('100.0000', $balance->average_cost);
        $screen->call('openStock', $variant->id)->set('operation', 'REMOVE')->set('quantity', '3')->set('note', 'Damaged cables')->call('save')->assertHasNoErrors();
        $screen->call('openStock', $variant->id)->set('operation', 'COUNT')->set('quantity', '5')->set('note', 'Physical count correction')->call('save')->assertHasNoErrors();
        $this->assertSame(5, $balance->refresh()->qty_on_hand);
        $this->assertSame([10, -3, -2], AccessoryStockMovement::orderBy('id')->pluck('quantity_delta')->all());
        $this->assertSame(3, JournalEntry::where('source_key', 'like', 'accessory-movement:%')->count());
        $screen->call('editProduct', $variant->id)->set('productName', 'USB C charger')->set('salePrice', '350')->call('save')->assertHasNoErrors();
        $this->assertSame('350.00', $variant->refresh()->default_selling_price);
        $this->assertSame(5, $balance->refresh()->qty_on_hand);
        $screen->call('openStock', $variant->id)->set('operation', 'REMOVE')->set('quantity', '99')->set('note', 'Too many')->call('save')->assertHasErrors('quantity');
        $this->assertSame(5, $balance->refresh()->qty_on_hand);
    }

    public function test_stale_stock_correction_is_rejected_and_reserved_stock_cannot_be_removed(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->accessoryVariant();
        $screen = Livewire::test(Accessories::class)->call('openStock', $variant->id)->set('quantity', '5')->set('cost', '100')->set('note', 'Count');
        app(AccessoryStockService::class)->adjust($this->unitTwo->id, $variant->id, 2, '100', 'Other entry', $owner);
        $screen->call('save')->assertHasErrors('quantity');
        $this->assertSame(2, AccessoryStockBalance::sole()->qty_on_hand);
        app(AccessoryStockService::class)->reserve($this->unitTwo->id, $variant->id, 2);
        $screen->call('openStock', $variant->id)->set('operation', 'COUNT')->set('quantity', '0')->set('note', 'Count')->call('save')->assertHasErrors('quantity');
        $this->assertSame(2, AccessoryStockBalance::sole()->qty_on_hand);
    }

    public function test_label_preview_uses_saved_product_info_selected_fields_and_copies(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1771));
        $phone->update(['battery_health' => 93, 'cycle_count' => 234, 'box_kit' => 'Full box', 'expected_selling_price' => '65000']);
        Livewire::test(PosTerminal::class)->set('phoneSearch', $phone->primary_imei)->call('scanProduct')->call('openLabels')->assertSet('labelsOpen', true)->assertSee('Print product stickers');
        $params = ['phones' => [$phone->id], 'fields' => ['barcode', 'identifier', 'price', 'battery', 'kit', 'cycle'], 'copies' => 2, 'width' => 60, 'height' => 40];
        $response = $this->get(route('product-labels', $params))->assertOk()->assertSee('<svg', false)->assertSee('93%')->assertSee('234')->assertSee('Full box')->assertSee('65,000.00');
        $this->assertSame(2, substr_count($response->getContent(), '<article class="label details-'));
        $params['fields'] = ['identifier'];
        $this->get(route('product-labels', $params))->assertOk()->assertDontSee('<svg', false)->assertDontSee('93%')->assertDontSee('Full box');
        $other = $this->staff('manager', [$this->unitOne->id]);
        $this->actingAs($other)->get(route('product-labels', $params))->assertForbidden();
    }

    public function test_accessory_labels_and_print_limits_and_permissions(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $variant = $this->accessoryVariant();
        $params = ['accessories' => [$variant->id], 'fields' => ['barcode', 'price'], 'copies' => 1, 'width' => 50, 'height' => 30];
        $this->get(route('product-labels', $params))->assertOk()->assertSee('2,200.00')->assertSee('<svg', false);
        $params['copies'] = 500;
        $this->getJson(route('product-labels', $params))->assertUnprocessable();
        $cashier = $this->staff('cashier', [$this->unitTwo->id]);
        Livewire::actingAs($cashier)->test(Accessories::class)->call('openStock', $variant->id)->assertForbidden();
    }
}
