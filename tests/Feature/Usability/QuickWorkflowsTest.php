<?php

namespace Tests\Feature\Usability;

use App\Domain\Purchases\PurchaseService;
use App\Exceptions\ErpException;
use App\Livewire\Catalog\QuickPhoneModel;
use App\Livewire\Inventory\BulkEntry;
use App\Livewire\Inventory\InventoryGrid;
use App\Livewire\Payroll\SalaryIndex;
use App\Livewire\Pos\PosTerminal;
use App\Livewire\Purchases\PurchaseForm;
use App\Livewire\Purchases\PurchaseLots;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseLot;
use App\Models\SerializedUnit;
use App\Models\Setting;
use App\Models\StaffMember;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\BusinessClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class QuickWorkflowsTest extends TestCase
{
    use BuildsErpScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_salary_page_adds_salary_staff_in_popup_without_creating_login(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        Livewire::actingAs($owner)->test(SalaryIndex::class)->assertSee('+ Add staff')->call('openAddStaff')->assertSet('addStaffOpen', true)->set('newStaffName', 'New salary person')->set('newStaffSalary', '18000')->call('saveNewStaff')->assertHasNoErrors()->assertSet('addStaffOpen', false)->assertSee('New salary person')->assertSee('18,000.00');
        $this->assertSame(1, StaffMember::count());
        $this->assertSame(1, User::count());
        Livewire::actingAs($owner)->test(SalaryIndex::class)->call('openAddStaff')->set('newStaffName', 'NEW SALARY PERSON')->call('saveNewStaff')->assertHasErrors('newStaffName');
    }

    public function test_inventory_transfer_confirms_in_place_with_notes_and_memo(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1501));
        Livewire::actingAs($owner)->test(InventoryGrid::class)->call('openTransfer', $phone->id)->assertSee('Confirm transfer')->call('closeTransfer')->assertSet('transferPhoneId', null)->call('openTransfer', $phone->id)->set('transferDestination', (string) $this->unitOne->id)->set('transferNotes', 'Sent to main counter')->call('confirmTransfer')->assertHasNoErrors()->assertNoRedirect()->assertSet('transferPhoneId', null)->assertSee('Print transfer memo');
        $this->assertSame($this->unitOne->id, $phone->refresh()->current_unit_id);
        $this->assertSame('Sent to main counter', StockTransfer::sole()->notes);
    }

    public function test_pos_quick_views_keep_sale_cart_tenders_and_notes_and_hide_full_sidebar(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitTwo, $this->phoneVariant(), $this->validImei(1502));
        $form = Livewire::actingAs($owner)->test(PosTerminal::class)->call('addPhone', $phone->id)->set('payments.0.amount', '5000')->set('notes', 'Keep draft sale')->call('openQuickTool', 'stock')->assertSet('quickTool', 'stock')->assertSee('Done · back to POS')->assertSee('iframe', false)->call('closeQuickTool')->assertSet('notes', 'Keep draft sale')->assertSet('payments.0.amount', '5000')->assertSet('lines.0.reference_id', $phone->id);
        $this->get(route('staff.salary', ['quick' => 1]))->assertOk()->assertSee('+ Add staff')->assertDontSee('<aside', false);
        $this->get(route('staff.salary'))->assertOk()->assertDontSee('Reference data')->assertDontSee('route(\'transfers.create\')');
        $cashier = $this->staff('cashier', [$this->unitTwo->id]);
        Livewire::actingAs($cashier)->test(PosTerminal::class)->call('openQuickTool', 'settings')->assertForbidden();
    }

    public function test_lot_quantity_and_typed_model_then_scan_partial_receipt_are_easy_and_atomic(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $form = Livewire::actingAs($owner)->test(PurchaseLots::class);
        $key = array_key_first($form->get('rows'));
        $form->set('supplierName', 'New lot supplier')->set("rows.$key.new_model", true)->set("rows.$key.brand_name", 'Fresh brand')->set("rows.$key.model_name", 'New phone model')->set("rows.$key.storage", '256GB')->set("rows.$key.country", 'Japan')->set("rows.$key.color", 'Blue')->set("rows.$key.unit_cost", '10000')->set("rows.$key.expected_selling_price", '14000')->set("rows.$key.quantity", 20)->call('save')->assertHasNoErrors();
        $lot = PurchaseLot::sole();
        $this->assertSame(20, $lot->lines()->count());
        $this->assertSame(1, Product::where('name', 'New phone model')->count());
        $this->assertSame(0, SerializedUnit::count());
        for ($i = 0; $i < 10; $i++) {
            $form->set('scan', $this->validImei(1510 + $i))->call('scanImei')->assertHasNoErrors();
        }
        $this->assertCount(10, array_filter($form->get('receipt'), fn ($row) => $row['selected']));
        $form->set('receiptPaymentStatus', 'PARTIAL')->set('paidAmount', '30000')->call('receive')->assertHasNoErrors()->assertSee('Pending')->assertSee('Add received phones to stock');
        $this->assertSame(10, SerializedUnit::count());
        $this->assertSame('14000.00', SerializedUnit::first()->expected_selling_price);
        $this->assertSame(10, $lot->lines()->where('status', 'PENDING')->count());
        $this->assertSame('70000.00', Purchase::sole()->due_amount);
        $form->call('closeLot')->assertSet('lotId', null)->assertSee('Receive phones →');
    }

    public function test_catalog_and_import_can_add_model_and_variant_in_one_popup_without_stock(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        $form = Livewire::actingAs($owner)->test(QuickPhoneModel::class)->call('show')->set('model.brand_name', 'Reusable brand')->set('model.model_name', 'Reusable model')->set('model.storage', '512GB')->set('model.color', 'White')->set('model.expected_selling_price', '25000')->call('save')->assertHasNoErrors()->assertDispatched('catalog-model-added');
        $form->call('show')->set('model.brand_name', 'Reusable brand')->set('model.model_name', 'Reusable model')->set('model.storage', '512GB')->set('model.color', 'White')->call('save')->assertHasNoErrors();
        $this->assertSame(1, Product::count());
        $this->assertSame(1, ProductVariant::count());
        $this->assertSame(0, SerializedUnit::count());
    }

    public function test_bulk_entry_can_type_a_new_model_without_an_existing_variant_id(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        Livewire::actingAs($owner)->test(BulkEntry::class)->set('modelDraft.new_model', true)->set('modelDraft.brand_name', 'Bulk brand')->set('modelDraft.model_name', 'Bulk model')->set('modelDraft.storage', '128GB')->set('unitCost', '12000')->set('payload', $this->validImei(1541))->call('save')->assertHasNoErrors();
        $this->assertSame(1, SerializedUnit::count());
        $this->assertSame('Bulk model', Product::sole()->name);
    }

    public function test_new_catalog_rows_roll_back_when_purchase_validation_fails(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        try {
            app(PurchaseService::class)->create(['business_unit_id' => $this->unitTwo->id, 'purchase_date' => BusinessClock::today()->toDateString(), 'paid_amount' => '200'], [['line_type' => 'PHONE', 'new_model' => true, 'brand_name' => 'Must roll back', 'model_name' => 'Invalid purchase model', 'unit_cost' => '100', 'imei_1' => $this->validImei(1542)]], $owner);
            $this->fail('Overpayment must reject this purchase.');
        } catch (ErpException $e) {
            $this->assertSame(0, Product::count());
            $this->assertSame(0, ProductVariant::count());
            $this->assertSame(0, Purchase::count());
        }
    }

    public function test_purchase_save_creates_typed_model_without_separate_catalog_page(): void
    {
        $owner = $this->staff('owner', [$this->unitTwo->id]);
        Livewire::actingAs($owner)->test(PurchaseForm::class)->set('receiveNow', false)->set('lines.0.new_model', true)->set('lines.0.brand_name', 'Phone brand')->set('lines.0.model_name', 'Type to save model')->set('lines.0.storage', '128GB')->set('lines.0.color', 'Black')->set('lines.0.country', 'USA')->set('lines.0.unit_cost', '8000')->set('lines.0.imei_1', $this->validImei(1540))->call('save')->assertHasNoErrors();
        $this->assertSame('Type to save model', Purchase::sole()->lines->first()->variant->product->name);
        $this->assertSame(1, ProductVariant::count());
    }
}
