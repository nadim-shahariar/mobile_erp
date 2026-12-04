<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Domain\Deliveries\ExternalDeliveryService;
use App\Enums\Custody;
use App\Livewire\Pos\PosTerminal;
use App\Livewire\Pos\StockHandoff;
use App\Models\Account;
use App\Models\Customer;
use App\Models\ExternalDelivery;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Support\BusinessClock;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class ExternalDeliveryTest extends TestCase
{
    use BuildsErpScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    private function send($owner, $phone): ExternalDelivery
    {
        return app(ExternalDeliveryService::class)->send(['unit_id' => $this->unitOne->id, 'imei' => $phone->primary_imei, 'recipient_type' => 'SHOP', 'name' => 'Neighbour Shop', 'phone' => '01700000000', 'price' => '10000', 'deposit' => '2000', 'method' => 'CASH', 'notes' => '', 'key' => (string) Str::uuid()], $owner);
    }

    public function test_delivery_references_do_not_collide_across_branches(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $variant = $this->phoneVariant();
        $phoneOne = $this->addPhoneToStock($owner, $this->unitOne, $variant, $this->validImei(704), '5000');
        $phoneTwo = $this->addPhoneToStock($owner, $this->unitTwo, $variant, $this->validImei(705), '5000');
        $service = app(ExternalDeliveryService::class);

        $first = $service->send([
            'unit_id' => $this->unitOne->id, 'imei' => $phoneOne->primary_imei, 'recipient_type' => 'PERSON',
            'name' => 'Buyer One', 'phone' => '01700000011', 'price' => '10000', 'deposit' => '0',
            'method' => 'CASH', 'notes' => '', 'key' => (string) Str::uuid(),
        ], $owner);

        $second = $service->send([
            'unit_id' => $this->unitTwo->id, 'imei' => $phoneTwo->primary_imei, 'recipient_type' => 'PERSON',
            'name' => 'Buyer Two', 'phone' => '01700000012', 'price' => '10000', 'deposit' => '0',
            'method' => 'CASH', 'notes' => '', 'key' => (string) Str::uuid(),
        ], $owner);

        $this->assertNotSame($first->reference_no, $second->reference_no);
        $this->assertStringStartsWith('EXT-', $first->reference_no);
    }

    public function test_temporary_delivery_is_not_a_sale_and_return_preserves_cycle_and_refunds_deposit(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(701), '5000');
        $cycle = $phone->activeCycle->id;
        $delivery = $this->send($owner, $phone);
        $this->assertSame(Custody::AtExternalParty, $phone->refresh()->current_custody);
        $this->assertSame(0, Sale::count());
        $this->assertFalse($phone->isSellable());
        $service = app(ExternalDeliveryService::class);
        $service->receiveReturn($delivery->id, 'CASH', $owner);
        $count = JournalEntry::count();
        $service->receiveReturn($delivery->id, 'CASH', $owner);
        $this->assertSame($count, JournalEntry::count());
        $this->assertSame($cycle, $phone->refresh()->activeCycle->id);
        $this->assertTrue($phone->isSellable());
        $deposits = Account::where('code', '2400')->sole();
        $this->assertSame(Money::of($deposits->debitTotal())->amount, Money::of($deposits->creditTotal())->amount);
    }

    public function test_handoff_resets_deposit_and_rotates_the_request_key_after_sending(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(703), '5000');

        $component = Livewire::actingAs($owner)
            ->test(StockHandoff::class, ['unitId' => (string) $this->unitOne->id])
            ->set('open', true)
            ->set('imei', $phone->primary_imei)
            ->call('lookup')
            ->set('destination', 'PERSON')
            ->set('name', 'Temporary Buyer')
            ->set('phone', '01700000003')
            ->set('price', '10000')
            ->set('deposit', '2000');

        $key = $component->get('requestKey');
        $component->call('send')->assertHasNoErrors();

        $this->assertSame('0', $component->get('deposit'));
        $this->assertSame('', $component->get('imei'));
        $this->assertNotSame($key, $component->get('requestKey'));
        $this->assertSame(Custody::AtExternalParty, $phone->refresh()->current_custody);
    }

    public function test_pos_search_finds_outgoing_and_sold_due_phones_by_model_and_recipient(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id, $this->unitTwo->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(710), '5000');
        $delivery = $this->send($owner, $phone);
        $phone->variant->product->update(['model' => 'MODEL-LOOKUP-710']);
        foreach (['Neighbour Shop', 'MODEL-LOOKUP-710', $phone->primary_imei] as $term) {
            Livewire::actingAs($owner)->test(PosTerminal::class)
                ->set('unitId', (string) $this->unitOne->id)->set('phoneSearch', $term)
                ->assertSee('With shop / person · return or mark sold')
                ->call('openDeliveryPhone', $delivery->id)->assertHasNoErrors()
                ->assertSet('focusedPhoneId', $phone->id)
                ->assertDispatched('open-pos-phone-actions', phoneId: $phone->id);
        }
        $sale = app(ExternalDeliveryService::class)->confirmSale($delivery->id, '10000', '0', 'BKASH', BusinessClock::today()->addDays(7)->toDateString(), $owner);
        $this->assertSame('8000.00', $sale->due_total);
        Livewire::actingAs($owner)->test(PosTerminal::class)
            ->set('unitId', (string) $this->unitOne->id)->set('phoneSearch', 'Neighbour Shop')
            ->assertSee('Sold · collect remaining due');
        Livewire::actingAs($owner)->test(PosTerminal::class)
            ->set('unitId', (string) $this->unitTwo->id)->set('phoneSearch', 'Neighbour Shop')
            ->assertDontSee('Sold · collect remaining due');
    }

    public function test_configured_shop_credit_limit_still_applies_to_a_delivery_sale(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(713), '5000');
        $delivery = $this->send($owner, $phone);
        $delivery->customer->update(['credit_limit' => '1000.00']);
        Livewire::actingAs($owner)->test(StockHandoff::class, ['unitId' => (string) $this->unitOne->id])
            ->call('openPhoneActions', $phone->id)->set('salePayment', 'DUE')
            ->call('sellPhone', $delivery->id)->assertHasErrors('delivery');
        $this->assertSame('OUT', $delivery->refresh()->status);
        $this->assertSame(Custody::AtExternalParty, $phone->refresh()->current_custody);
        $this->assertSame(0, Sale::count());
    }

    public function test_full_payment_deducts_deposit_and_partial_due_can_be_collected_with_bkash(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(711), '5000');
        $delivery = $this->send($owner, $phone);
        Livewire::actingAs($owner)->test(StockHandoff::class, ['unitId' => (string) $this->unitOne->id, 'embedded' => true])
            ->call('openPhoneActions', $phone->id)->set('salePayment', 'FULL')->assertSet('paidNow', '8000.00')
            ->set('price', '11000')->set('method', 'BKASH')->call('sellPhone', $delivery->id)->assertHasNoErrors();
        $sale = $delivery->refresh()->sale;
        $this->assertSame('0.00', $sale->due_total);
        $this->assertSame('9000.00', $sale->payments->sole()->amount);

        $phoneTwo = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(712), '5000');
        $second = $this->send($owner, $phoneTwo);
        Livewire::actingAs($owner)->test(StockHandoff::class, ['unitId' => (string) $this->unitOne->id])
            ->call('openPhoneActions', $phoneTwo->id)->set('salePayment', 'PARTIAL')->set('paidNow', '3000')
            ->call('sellPhone', $second->id)->assertHasNoErrors()
            ->assertSet('collectAmount', '5000.00')->set('method', 'BKASH')->set('collectAmount', '5000')->call('collect')->assertHasNoErrors();
        $this->assertSame('0.00', $second->refresh()->sale->due_total);
    }

    public function test_confirm_sale_applies_deposit_and_scan_imei_collects_only_that_invoice_due(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(702), '5000');
        $delivery = $this->send($owner, $phone);
        $this->assertSame('SHOP', $delivery->customer->type->value);
        $delivery->customer->update(['credit_limit' => '50000.00']);
        $sale = app(ExternalDeliveryService::class)->confirmSale($delivery->id, '10000', '3000', 'CASH', BusinessClock::today()->addDays(7)->toDateString(), $owner);
        $this->assertSame('2000.00', $sale->deposit_credit);
        $this->assertSame('5000.00', $sale->due_total);
        $this->assertSame('3000.00', $sale->payments->sole()->amount);
        $this->assertSame(Custody::WithCustomer, $phone->refresh()->current_custody);
        $this->assertSame(1, $phone->cycles()->count());
        $this->assertNull($phone->activeCycle);
        Livewire::actingAs($owner)->test(StockHandoff::class, ['unitId' => (string) $this->unitOne->id])
            ->set('open', true)->set('imei', $phone->primary_imei)->call('lookup')->assertHasNoErrors()
            ->assertSet('collectInvoiceId', (string) $sale->id)->set('collectAmount', '5000')->call('collect')->assertHasNoErrors();
        $this->assertSame('0.00', $sale->refresh()->due_total);
        $this->actingAs($owner)->get(route('invoices.show', $sale))->assertOk()->assertSee('deposit already applied');
        foreach (JournalEntry::all() as $entry) {
            $this->assertSame(Money::of((string) $entry->totalDebit())->amount, Money::of((string) $entry->totalCredit())->amount);
        }
    }

    public function test_name_only_delivery_refuses_when_two_customers_share_the_name(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(731), '5000');
        Customer::create(['name' => 'Rahim', 'phone' => '01700000301', 'type' => 'PERSON', 'is_active' => true]);
        Customer::create(['name' => 'rahim', 'phone' => '01700000302', 'type' => 'PERSON', 'is_active' => true]);

        try {
            app(ExternalDeliveryService::class)->send(['unit_id' => $this->unitOne->id, 'imei' => $phone->primary_imei, 'recipient_type' => 'PERSON', 'name' => 'Rahim', 'phone' => '', 'price' => '10000', 'deposit' => '0', 'method' => 'CASH', 'notes' => '', 'key' => (string) Str::uuid()], $owner);
            $this->fail('An ambiguous name was matched to an existing customer.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('phone', $exception->errors());
        }

        $this->assertSame(0, ExternalDelivery::count());
    }

    public function test_name_only_delivery_reuses_the_single_customer_with_that_name(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(732), '5000');
        $karim = Customer::create(['name' => 'Karim Store', 'type' => 'SHOP', 'is_active' => true]);

        $delivery = app(ExternalDeliveryService::class)->send(['unit_id' => $this->unitOne->id, 'imei' => $phone->primary_imei, 'recipient_type' => 'SHOP', 'name' => 'Karim Store', 'phone' => '', 'price' => '10000', 'deposit' => '0', 'method' => 'CASH', 'notes' => '', 'key' => (string) Str::uuid()], $owner);

        $this->assertSame($karim->id, $delivery->customer_id);
    }
}
