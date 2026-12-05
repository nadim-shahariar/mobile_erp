<?php

declare(strict_types=1);

namespace Tests\Feature\Dues;

use App\Domain\Purchases\SupplierStockBillService;
use App\Domain\Sales\SaleService;
use App\Enums\CustomerType;
use App\Livewire\Dues\DueCenter;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class DueCenterTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function dueSale($owner, string $name, int $imeiSeed, string $price = '60000', string $paid = '45000'): Sale
    {
        $customer = Customer::create(['type' => CustomerType::Shop, 'name' => $name, 'phone' => '0171'.$imeiSeed, 'credit_limit' => '1000000', 'is_active' => true]);
        $unit = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei($imeiSeed));

        return app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id, 'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $unit->id, 'unit_price' => $price]],
            'payments' => [['method' => 'CASH', 'amount' => $paid]],
        ], $owner);
    }

    private function supplierBill($owner, string $name, string $total, string $paid = '0'): Purchase
    {
        $supplier = Supplier::create(['name' => $name, 'type' => Supplier::TYPE_BUSINESS, 'is_active' => true]);

        return app(SupplierStockBillService::class)->record($supplier->id, $this->unitOne, $total, $paid, $paid === '0' ? null : 'CASH', 'test-'.$name, $owner);
    }

    public function test_lists_customer_dues_and_collects_partial_then_full(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $sale = $this->dueSale($owner, 'Rahim Telecom', 701);

        $page = Livewire::actingAs($owner)->test(DueCenter::class)
            ->assertSee('Rahim Telecom')->assertSee('15,000.00')
            ->call('openCustomer', $sale->customer_id)->assertSet('amount', '15000.00')
            ->set('amount', '6000')->set('method', 'BKASH')->set('reference', 'TRX1')
            ->call('savePayment')->assertHasNoErrors()->assertSet('partyType', null)->assertSee('Collected');
        $this->assertSame('9000.00', (string) $sale->refresh()->due_total);
        $this->assertSame(1, CustomerPayment::count());

        $page->call('openCustomer', $sale->customer_id)->assertSet('amount', '9000.00')->call('savePayment')->assertHasNoErrors()
            ->assertSee('No customer dues in this branch.');
        $this->assertSame('0.00', (string) $sale->refresh()->due_total);
    }

    public function test_customer_overpayment_is_rejected_and_nothing_posts(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $sale = $this->dueSale($owner, 'Over Pay Shop', 702);
        Livewire::actingAs($owner)->test(DueCenter::class)->call('openCustomer', $sale->customer_id)
            ->set('amount', '20000')->call('savePayment')->assertHasErrors('amount')->assertSet('partyType', 'customer');
        $this->assertSame(0, CustomerPayment::count());
        $this->assertSame('15000.00', (string) $sale->refresh()->due_total);
    }

    public function test_supplier_due_is_paid_oldest_first_and_overpay_is_blocked(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $first = $this->supplierBill($owner, 'Alpha Wholesale', '1000', '200');

        $page = Livewire::actingAs($owner)->test(DueCenter::class)->call('setTab', 'suppliers')
            ->assertSee('Alpha Wholesale')->assertSee('800.00')
            ->call('openSupplier', $first->supplier_id)->assertSet('amount', '800.00')
            ->set('amount', '900')->call('savePayment')->assertHasErrors('amount');
        $this->assertSame(0, SupplierPayment::count());

        $page->set('amount', '500')->set('method', 'NAGAD')->call('savePayment')->assertHasNoErrors()->assertSee('Paid');
        $this->assertSame('300.00', (string) $first->refresh()->due_amount);
        $this->assertSame('700.00', (string) $first->paid_amount);
    }

    public function test_permissions_hide_tabs_and_block_actions(): void
    {
        $staff = $this->staff('staff', [$this->unitOne->id]);
        Livewire::actingAs($staff)->test(DueCenter::class)->assertForbidden();

        $cashier = $this->staff('cashier', [$this->unitOne->id]);
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $bill = $this->supplierBill($owner, 'Hidden Supplier', '500');
        Livewire::actingAs($cashier)->test(DueCenter::class)->assertSet('tab', 'customers')
            ->assertDontSee('Supplier due · pay')->call('openSupplier', $bill->supplier_id)->assertForbidden();

        $this->actingAs($cashier)->get(route('dues.index'))->assertOk()->assertSee('Due collection &amp; payment', false);
    }
}
