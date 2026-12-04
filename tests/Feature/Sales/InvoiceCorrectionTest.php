<?php

declare(strict_types=1);

namespace Tests\Feature\Sales;

use App\Domain\Sales\CustomerPaymentService;
use App\Domain\Sales\SaleCorrectionService;
use App\Domain\Sales\SaleService;
use App\Enums\PaymentMethod;
use App\Exceptions\DomainRuleViolationException;
use App\Livewire\Sales\EditInvoice;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Sale;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class InvoiceCorrectionTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function cashSale(int $paid = 60000): Sale
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Correct Me', 'phone' => '01700000101', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2501), '50000');

        return app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => $paid > 0 ? [['method' => 'CASH', 'amount' => (string) $paid]] : [],
        ], $owner);
    }

    public function test_cash_invoice_price_can_be_corrected_with_balanced_adjustment_journal(): void
    {
        $sale = $this->cashSale();
        $owner = $sale->creator;
        $line = $sale->items->sole();
        $journals = JournalEntry::count();

        Livewire::actingAs($owner)
            ->test(EditInvoice::class, ['sale' => $sale])
            ->set("lines.{$line->id}.unit_price", '65000')
            ->set("lines.{$line->id}.reference_buy_price", '45000')
            ->call('save')
            ->assertHasNoErrors()
            ->assertRedirect(route('invoices.show', $sale));

        $sale->refresh();
        $this->assertSame('65000.00', $sale->grand_total);
        $this->assertSame('60000.00', $sale->paid_total);
        $this->assertSame('5000.00', $sale->due_total);
        $this->assertSame(1, $sale->edit_count);
        $this->assertNotNull($sale->edited_at);
        $this->actingAs($owner)->get(route('invoices.show', $sale))->assertOk()->assertSee('Edit invoice');
        $this->assertSame('65000.00', $sale->items()->sole()->line_total);
        $this->assertSame('45000.00', $sale->items()->sole()->reference_buy_price);
        $this->assertSame($journals + 1, JournalEntry::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'sale.corrected', 'auditable_id' => $sale->id]);
        $this->assertEqualsWithDelta(0.0, JournalEntry::all()->sum(fn (JournalEntry $entry) => abs((float) $entry->totalDebit() - (float) $entry->totalCredit())), 0.001);
    }

    public function test_invoice_with_due_can_be_corrected_downwards_without_touching_payments(): void
    {
        $sale = $this->cashSale(30000);
        $owner = $sale->creator;
        $line = $sale->items->sole();

        Livewire::actingAs($owner)
            ->test(EditInvoice::class, ['sale' => $sale])
            ->set("lines.{$line->id}.unit_price", '55000')
            ->call('save')
            ->assertHasNoErrors();

        $sale->refresh();
        $this->assertSame('55000.00', $sale->grand_total);
        $this->assertSame('30000.00', $sale->paid_total);
        $this->assertSame('25000.00', $sale->due_total);
    }

    public function test_due_schedule_invoice_can_be_corrected_and_schedule_balance_follows(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Due Schedule Customer', 'phone' => '01700000103', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2503), '50000');
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [['method' => 'CASH', 'amount' => '30000']],
            'repayment_plan' => ['type' => 'DUE', 'first_date' => now()->addMonth()->toDateString()],
        ], $owner);
        $line = $sale->items->sole();
        $this->assertSame('30000.00', $sale->paymentSchedules()->sole()->amount);

        Livewire::actingAs($owner)->test(EditInvoice::class, ['sale' => $sale])
            ->set("lines.{$line->id}.unit_price", '55000')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('55000.00', $sale->refresh()->grand_total);
        $this->assertSame('25000.00', $sale->due_total);
        $this->assertSame('25000.00', $sale->paymentSchedules()->sole()->amount);
        $this->assertSame(1, $sale->edit_count);
    }

    public function test_correction_below_paid_amount_is_rejected_and_leaves_invoice_unchanged(): void
    {
        $sale = $this->cashSale();
        $owner = $sale->creator;
        $line = $sale->items->sole();

        Livewire::actingAs($owner)
            ->test(EditInvoice::class, ['sale' => $sale])
            ->set("lines.{$line->id}.unit_price", '55000')
            ->call('save')
            ->assertHasErrors('sale');

        $this->assertSame('60000.00', $sale->refresh()->grand_total);
        $this->assertSame(0, $sale->edit_count);
    }

    public function test_installment_invoice_and_cashier_are_blocked(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $customer = Customer::create(['name' => 'Installment Customer', 'phone' => '01700000102', 'type' => 'PERSON', 'is_active' => true]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2502), '50000');
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'customer_id' => $customer->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [],
            'repayment_plan' => ['type' => 'INSTALLMENT', 'first_date' => now()->addMonth()->toDateString(), 'monthly_amount' => '10000'],
        ], $owner);

        $this->expectException(DomainRuleViolationException::class);
        app(SaleCorrectionService::class)->update($sale, ['lines' => []], $owner);
    }

    public function test_cashier_cannot_open_the_invoice_correction_screen(): void
    {
        $sale = $this->cashSale();
        $cashier = $this->staff('cashier', [$this->unitOne->id]);

        $this->actingAs($cashier)->get(route('invoices.edit', $sale))->assertForbidden();
        $this->actingAs($cashier)->get(route('invoices.show', $sale))->assertOk()->assertDontSee('Edit invoice');
    }

    public function test_corrected_invoice_keeps_subtotal_after_line_discounts_like_pos(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2511), '50000');
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000', 'discount' => '1000']],
            'discount_total' => '500',
            'payments' => [['method' => 'CASH', 'amount' => '58500']],
        ], $owner);
        $this->assertSame('59000.00', $sale->subtotal);

        $corrected = app(SaleCorrectionService::class)->update($sale, ['notes' => 'Customer asked for a note'], $owner);

        $this->assertSame('59000.00', $corrected->subtotal);
        $this->assertSame('58500.00', $corrected->grand_total);
    }

    public function test_correction_cannot_set_price_below_cost(): void
    {
        $sale = $this->cashSale();
        $owner = $sale->creator;
        $line = $sale->items->sole();

        try {
            app(SaleCorrectionService::class)->update($sale, ['lines' => [$line->id => ['unit_price' => '40000']]], $owner);
            $this->fail('A below-cost correction was accepted.');
        } catch (DomainRuleViolationException $exception) {
            $this->assertStringContainsString('below buying price', $exception->getMessage());
        }

        $this->assertSame('60000.00', $sale->refresh()->grand_total);
    }

    public function test_customer_cannot_be_changed_after_collections_were_allocated(): void
    {
        $sale = $this->cashSale(30000);
        $owner = $sale->creator;
        app(CustomerPaymentService::class)->collect(
            $sale->customer, $this->unitOne, PaymentMethod::Cash, '5000', null, null, $owner,
        );
        $other = Customer::create(['name' => 'Someone Else', 'phone' => '01700000199', 'type' => 'PERSON', 'is_active' => true]);

        $this->expectException(DomainRuleViolationException::class);
        $this->expectExceptionMessage('Reverse those collections');
        app(SaleCorrectionService::class)->update($sale, ['customer_id' => $other->id], $owner);
    }
}
