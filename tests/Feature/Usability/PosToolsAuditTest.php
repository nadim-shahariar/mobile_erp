<?php

namespace Tests\Feature\Usability;

use App\Domain\Inventory\AccessoryStockService;
use App\Enums\AccessoryMovementReason;
use App\Livewire\Pos\PosTerminal;
use App\Models\Setting;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class PosToolsAuditTest extends TestCase
{
    use BuildsErpScenario,RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_counter_tools_open_authorized_quick_pages_and_back_office_tools_are_in_home(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $form = Livewire::test(PosTerminal::class);
        $tools = ['stock' => 'inventory.index', 'accessories' => 'accessories.index', 'new-purchase' => 'purchases.create', 'lots' => 'purchase-lots', 'customers' => 'customers.index', 'suppliers' => 'suppliers.index', 'invoices' => 'sales.index', 'transfers' => 'transfers.index', 'history' => 'imei.history'];
        foreach ($tools as $key => $route) {
            $form->call('openQuickTool', $key)->assertSet('quickTool', $key)->assertSee('Done · back to POS')->call('closeQuickTool')->assertSet('quickTool', null);
            $this->get(route($route, ['quick' => 1]))->assertOk()->assertDontSee('<aside', false);
        }
        foreach (['settings', 'staff', 'catalog', 'import', 'profit', 'salary', 'purchases', 'reminders'] as $tool) {
            Livewire::test(PosTerminal::class)->call('openQuickTool', $tool)->assertForbidden();
        }
        $home = $this->get(route('dashboard'))->assertOk()->assertSee('Home navigation')->assertSee('Shop management')->assertDontSee('Modules not enabled yet');
        foreach (['settings.index', 'staff.index', 'catalog.index', 'imports.phones', 'product-sheet', 'staff.salary', 'purchases.index', 'payment-reminders'] as $route) {
            $home->assertSee(route($route), false);
            $this->get(route($route))->assertOk()->assertSee('Home navigation');
        }
    }

    public function test_handoff_button_is_visible_before_scanning_and_works_for_a_phone_added_to_the_cart(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1996));
        Livewire::test(PosTerminal::class)->assertSee('Send to shop / person · collect due')
            ->assertSee('Scan or select a phone to enable these actions.')
            ->call('addPhone', $phone->id)->call('openScannedPhoneActions')
            ->assertHasNoErrors()->assertDispatched('open-pos-phone-actions', phoneId: $phone->id);
    }

    public function test_stock_changes_in_tools_refresh_accessory_cart_without_losing_payment_or_notes(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $variant = $this->accessoryVariant();
        $service = app(AccessoryStockService::class);
        $service->receive($this->unitTwo->id, $variant->id, 3, '100', AccessoryMovementReason::Opening, $owner);
        $form = Livewire::test(PosTerminal::class)->call('addAccessory', $variant->id)->call('addAccessory', $variant->id)->set('payments.0.amount', '50')->set('notes', 'Keep this sale')->call('openQuickTool', 'accessories');
        $service->adjust($this->unitTwo->id, $variant->id, -2, null, 'Other stock removal', $owner);
        $form->call('closeQuickTool')->assertSet('lines.0.quantity', 1)->assertSet('lines.0.stock', 1)->assertSet('notes', 'Keep this sale')->assertSet('payments.0.amount', '50')->assertSee('Stock changed while a tool was open');
        $form->call('openQuickTool', 'accessories');
        $service->adjust($this->unitTwo->id, $variant->id, -1, null, 'Last unit removed', $owner);
        $form->call('closeQuickTool')->assertSet('lines', [])->assertSet('payments.0.amount', '50');
    }

    public function test_disabled_tools_and_removed_cart_rows_cannot_leave_transfer_selection(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitTwo);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1995));
        Livewire::test(PosTerminal::class)->call('addPhone', $phone->id)->call('selectAllTransferPhones')->call('removeLine', 0)->assertSet('selectedPhoneIds', []);
        Setting::put('features.purchase_lots', false);
        Setting::put('features.supplier_accounts', false);
        Setting::flushMemo();
        Livewire::test(PosTerminal::class)->call('openQuickTool', 'lots')->assertForbidden();
        Livewire::test(PosTerminal::class)->call('openQuickTool', 'suppliers')->assertForbidden();
    }
}
