<?php

namespace Tests\Feature\Sales;

use App\Domain\Inventory\ProductIntakeService;
use App\Domain\Sales\SellingPriceGuard;
use App\Livewire\Pos\PosTerminal;
use App\Models\Sale;
use App\Support\Money;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class SellingPriceGuardTest extends TestCase
{
    use BuildsErpScenario, RefreshDatabase;

    public function test_cost_includes_extra_cost_and_is_checked_after_discounts_even_when_posting_directly(): void
    {
        $this->bootErp();
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitOne);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2081), '10000');
        $phone->activeCycle->update(['allocated_direct_cost' => '1500', 'effective_cost_basis' => '11500']);
        $form = Livewire::test(PosTerminal::class)->call('addPhone', $phone->id)
            ->set('lines.0.unit_price', '11499')->assertSee('Selling price after discounts is below')
            ->set('payments.0.amount', '11499')->call('complete')->assertHasErrors('sale');
        $this->assertSame(0, Sale::count());
        $this->assertTrue($phone->refresh()->isSellable());
        $form->set('lines.0.unit_price', '12000')->set('invoiceDiscount', '501')->assertSee('Selling price after discounts is below')
            ->set('invoiceDiscount', '500')->assertDontSee('Selling price after discounts is below')
            ->set('payments.0.amount', '11500')->call('complete')->assertHasNoErrors();
        $this->assertSame('11500.00', Sale::sole()->grand_total);
    }

    public function test_accessory_quantity_and_line_discount_are_included_in_the_warning(): void
    {
        $this->bootErp();
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitOne);
        $variant = app(ProductIntakeService::class)->add(['name' => 'Cost check cable', 'sku' => 'COST-CABLE', 'quantity' => 3, 'buying_price' => '100', 'selling_price' => '150'], $this->unitOne, $owner)['variant'];
        Livewire::test(PosTerminal::class)->call('addAccessory', $variant->id)->call('addAccessory', $variant->id)
            ->set('lines.0.unit_price', '110')->set('lines.0.discount', '21')
            ->assertSee('Selling price after discounts is below')
            ->set('lines.0.discount', '20')->assertDontSee('Selling price after discounts is below');
    }

    public function test_invoice_discount_is_allocated_per_product_so_profit_on_another_line_cannot_hide_a_loss(): void
    {
        $guard = new SellingPriceGuard;
        $rows = [['net' => Money::of('100'), 'cost' => Money::of('99')], ['net' => Money::of('100'), 'cost' => Money::of('10')]];
        $this->assertSame([], $guard->warnings($rows, Money::of('2')));
        $this->assertArrayHasKey(0, $guard->warnings($rows, Money::of('2.01')));
        $this->assertArrayNotHasKey(1, $guard->warnings($rows, Money::of('2.01')));
    }
}
