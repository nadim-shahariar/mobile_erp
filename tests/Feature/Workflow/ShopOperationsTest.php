<?php

namespace Tests\Feature\Workflow;

use App\Domain\Expenses\ExpenseService;
use App\Domain\Inventory\ManualIntakeService;
use App\Domain\Inventory\ProductIntakeService;
use App\Domain\Payroll\SalaryService;
use App\Domain\Repairs\PhoneRepairService;
use App\Domain\Sales\SaleService;
use App\Livewire\Payroll\SalaryIndex;
use App\Livewire\Pos\PosTerminal;
use App\Livewire\Reports\ProductLedger;
use App\Livewire\Settings\UnitManager;
use App\Livewire\Staff\StaffIndex;
use App\Models\BusinessUnit;
use App\Models\SalaryMonth;
use App\Models\Setting;
use App\Models\StaffMember;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class ShopOperationsTest extends TestCase
{
    use BuildsErpScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_multiple_selected_phones_transfer_together_and_keep_unselected_cart_lines(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $phones = [];
        foreach ([1401, 1402, 1403] as $seed) {
            $phones[] = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei($seed));
        }
        $form = Livewire::actingAs($owner)->test(PosTerminal::class);
        foreach ($phones as $phone) {
            $form->call('addPhone', $phone->id);
        }
        $form->set('selectedPhoneIds', [(string) $phones[0]->id, (string) $phones[1]->id])->call('openBatchTransfer')->assertSet('transferPhoneIds', [$phones[0]->id, $phones[1]->id])->assertSee($phones[1]->primary_imei)
            ->set('transferDestination', (string) $this->unitOne->id)->call('transferSelectedPhone')->assertHasNoErrors()->assertSet('selectedPhoneIds', [])->assertSet('lines.0.reference_id', $phones[2]->id);
        $this->assertSame(2, StockTransfer::sole()->lines()->count());
        $this->assertSame($this->unitOne->id, $phones[0]->refresh()->current_unit_id);
        $this->assertSame($this->unitTwo->id, $phones[2]->refresh()->current_unit_id);
    }

    public function test_batch_is_atomic_when_one_phone_is_no_longer_available(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $a = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1404));
        $b = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1405));
        $form = Livewire::actingAs($owner)->test(PosTerminal::class)->call('addPhone', $a->id)->call('addPhone', $b->id)->call('selectAllTransferPhones')->call('openBatchTransfer');
        app(PhoneRepairService::class)->send($b->id, $this->unitTwo->id, $owner, (string) Str::uuid());
        $form->call('transferSelectedPhone')->assertHasErrors('unitTransfer');
        $this->assertSame(0, StockTransfer::count());
        $this->assertTrue($a->refresh()->isSellable());
    }

    public function test_create_remove_restore_units_and_reject_removing_stock(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $form = Livewire::actingAs($owner)->test(UnitManager::class)->set('newUnitName', 'Third showroom')->set('newUnitCode', 'u3')->call('createUnit')->assertHasNoErrors()->assertDispatched('units-changed');
        $unit = BusinessUnit::where('code', 'U3')->sole();
        $this->assertTrue($owner->fresh()->hasUnitAccess($unit->id));
        $form->call('removeUnit', $unit->id)->assertHasNoErrors();
        $this->assertFalse($unit->refresh()->is_active);
        $form->call('restoreUnit', $unit->id);
        $this->assertTrue($unit->refresh()->is_active);
        $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(1406));
        $form->call('removeUnit', $this->unitOne->id)->assertHasErrors('units');
        $this->assertTrue($this->unitOne->refresh()->is_active);
    }

    private function advance($owner, string $name, string $amount)
    {
        return app(ExpenseService::class)->record(['unit_id' => $this->unitTwo->id, 'recipient_type' => 'STAFF', 'recipient_name' => $name, 'amount' => $amount, 'reason' => 'Salary advance', 'from_salary' => true, 'salary_month' => BusinessClock::today()->format('Y-m'), 'payment_method' => 'CASH', 'idempotency_key' => (string) Str::uuid()], $owner);
    }

    public function test_salary_only_staff_can_become_login_without_splitting_salary_history(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $form = Livewire::actingAs($owner)->test(StaffIndex::class)->call('openSalaryMember')->set('name', 'Rafi Salary')->call('save')->assertHasNoErrors();
        $member = StaffMember::sole();
        $this->assertSame(1, User::count());
        app(SalaryService::class)->configure($this->unitTwo->id, 'member:'.$member->id, BusinessClock::today()->format('Y-m'), '10000', $owner);
        $first = $this->advance($owner, 'Rafi Salary', '2000');
        $form->call('openSalaryMember', $member->id)->set('name', 'Rafi Login')->set('loginEnabled', true)->set('email', 'rafi@example.test')->set('password', 'Secret!12345')->set('role', 'custom')->set('customPermissions', ['dashboard.view', 'inventory.view'])->call('save')->assertHasNoErrors();
        $user = User::where('email', 'rafi@example.test')->sole();
        $this->assertTrue(Hash::check('Secret!12345', $user->password));
        $this->assertSame($user->id, $member->refresh()->user_id);
        $this->assertTrue($user->can('inventory.view'));
        $this->assertFalse($user->can('pos.sell'));
        $second = $this->advance($owner, 'Rafi Login', '1000');
        $this->assertSame($first->salary_month_id, $second->salary_month_id);
        $this->assertSame($member->id, $second->staff_member_id);
        $this->assertSame(1, SalaryMonth::count());
        Livewire::actingAs($owner)->test(SalaryIndex::class)->assertViewHas('rows', fn ($rows) => count($rows) === 2 && collect($rows)->firstWhere('key', 'member:'.$member->id)['paid']->equals('3000'));
        $form->call('openModal', $user->id)->set('customPermissions', ['dashboard.view'])->call('save')->assertHasNoErrors();
        $this->assertFalse($user->fresh()->can('inventory.view'));
    }

    public function test_non_owner_cannot_grant_owner_or_access_other_unit_staff(): void
    {
        $manager = $this->staff('manager', [$this->unitOne->id]);
        Livewire::actingAs($manager)->test(StaffIndex::class)->call('openModal')->set('name', 'Escalation')->set('email', 'no@example.test')->set('password', 'Secret!12345')->set('unitIds', [$this->unitOne->id])->set('role', 'owner')->call('save')->assertHasErrors('role');
        $member = StaffMember::create(['name' => 'Other unit', 'normalized_name' => 'other unit', 'business_unit_id' => $this->unitTwo->id, 'is_active' => true]);
        Livewire::actingAs($manager)->test(StaffIndex::class)->call('openSalaryMember', $member->id)->assertForbidden();
    }

    public function test_profit_sheet_keeps_old_sale_after_restock_and_uses_repair_cost_snapshot(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1420));
        $oldCycle = $phone->activeCycle;
        $repair = app(PhoneRepairService::class)->send($phone->id, $this->unitTwo->id, $owner, (string) Str::uuid());
        app(PhoneRepairService::class)->receive($repair->id, '500', 'CASH', $owner);
        app(SaleService::class)->post(['business_unit_id' => $this->unitTwo->id, 'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']], 'payments' => [['method' => 'CASH', 'amount' => '60000']]], $owner);
        app(ManualIntakeService::class)->addPhone($phone->variant, ['primary_imei' => $phone->primary_imei], [], $this->unitTwo, '40000', $owner, existingUnit: $phone);
        Livewire::actingAs($owner)->test(ProductLedger::class)->set('search', $phone->primary_imei)->assertViewHas('rows', fn ($rows) => $rows->total() === 2)
            ->set('status', 'SOLD')->assertViewHas('rows', fn ($rows) => $rows->first()->profit->equals('9500') && Money::of($rows->first()->buying_unit)->equals('50000'))
            ->set('status', 'IN_STOCK')->assertViewHas('rows', fn ($rows) => $rows->first()->cost->equals('40000'));
    }

    public function test_invoice_discount_rounding_never_assigns_discount_to_free_item(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        $items = [];
        foreach (['Penny A' => '0.01', 'Penny B' => '0.01', 'Free gift' => '0.00'] as $name => $price) {
            $variant = app(ProductIntakeService::class)->add(['name' => $name, 'sku' => str_replace(' ', '-', $name), 'quantity' => 1, 'buying_price' => '0', 'selling_price' => $price], $this->unitTwo, $owner)['variant'];
            $items[] = ['line_type' => 'ACCESSORY', 'product_variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => $price];
        }
        app(SaleService::class)->post(['business_unit_id' => $this->unitTwo->id, 'items' => $items, 'discount_total' => '0.01', 'payments' => [['method' => 'CASH', 'amount' => '0.01']]], $owner);
        Livewire::actingAs($owner)->test(ProductLedger::class)->set('status', 'SOLD')->assertViewHas('pageRevenue', fn ($revenue) => $revenue->equals('0.01'))
            ->assertViewHas('rows', fn ($rows) => $rows->every(fn ($row) => ! $row->sold->isNegative()));
    }

    public function test_profit_sheet_combines_sold_stock_repair_accessories_and_filters(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $a = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1410), '15000');
        $b = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1411));
        $repair = app(PhoneRepairService::class)->send($b->id, $this->unitTwo->id, $owner, (string) Str::uuid(), 'Fix shop');
        $stock = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1412));
        $accessory = app(ProductIntakeService::class)->add(['name' => 'Sheet cable', 'sku' => 'SHEET-CABLE', 'quantity' => 5, 'buying_price' => '100', 'selling_price' => '200'], $this->unitTwo, $owner)['variant'];
        $sale = app(SaleService::class)->post(['business_unit_id' => $this->unitTwo->id, 'discount_total' => '100', 'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $a->id, 'unit_price' => '20000'], ['line_type' => 'ACCESSORY', 'product_variant_id' => $accessory->id, 'quantity' => 2, 'unit_price' => '200']], 'payments' => [['method' => 'CASH', 'amount' => '20300']]], $owner);
        $sheet = Livewire::actingAs($owner)->test(ProductLedger::class)->assertSee($a->primary_imei)->assertSee($b->primary_imei)->assertSee($stock->primary_imei)->assertSee('SHEET-CABLE')
            ->assertViewHas('rows', fn ($rows) => $rows->total() === 5)->assertViewHas('pageRevenue', fn ($sum) => $sum->equals('20300'));
        $sheet->set('status', 'SOLD')->assertViewHas('rows', fn ($rows) => $rows->total() === 2)->assertDontSee($b->primary_imei);
        $sheet->set('status', 'IN_REPAIR')->assertSee($b->primary_imei)->assertDontSee($a->primary_imei)->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $sheet->set('status', 'IN_STOCK')->set('type', 'PHONE')->assertSee($stock->primary_imei)->assertDontSee($b->primary_imei)->assertViewHas('rows', fn ($rows) => $rows->total() === 1);
        $sheet->set('status', 'ALL')->set('type', 'ALL')->set('period', 'today')->assertSee($a->primary_imei)->set('unit', (string) $this->unitOne->id)->assertViewHas('rows', fn ($rows) => $rows->total() === 0);
        $cashier = $this->staff('cashier', [$this->unitTwo->id]);
        $this->actingAs($cashier)->get(route('product-sheet'))->assertForbidden();
    }
}
