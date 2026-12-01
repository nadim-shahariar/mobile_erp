<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domain\Inventory\InventoryDeletionService;
use App\Domain\Inventory\UnitAccessoryService;
use App\Domain\Sales\SaleService;
use App\Exceptions\DomainRuleViolationException;
use App\Livewire\Inventory\InventoryGrid;
use App\Models\InventoryCycle;
use App\Models\InventoryEvent;
use App\Models\JournalEntry;
use App\Models\SerializedIdentifier;
use App\Models\SerializedUnit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class InventoryDeletionTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_mistaken_manual_phone_single_delete_removes_stock_reverses_journal_and_audits(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2201));
        app(UnitAccessoryService::class)->syncBundle($phone, ['adapter_name' => 'Adapter', 'adapter_price' => '250', 'cable_name' => 'Cable', 'cable_price' => '150'], $phone->activeCycle, $owner);
        $phone->refresh();
        $entryCount = JournalEntry::count();

        Livewire::actingAs($owner)
            ->test(InventoryGrid::class)
            ->call('deleteUnit', $phone->id)
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('serialized_units', ['id' => $phone->id]);
        $this->assertSame(0, InventoryCycle::where('serialized_unit_id', $phone->id)->count());
        $this->assertSame(0, InventoryEvent::where('serialized_unit_id', $phone->id)->count());
        $this->assertSame(0, SerializedIdentifier::where('serialized_unit_id', $phone->id)->count());
        $this->assertDatabaseMissing('serialized_unit_accessories', ['serialized_unit_id' => $phone->id]);
        $this->assertSame($entryCount + 1, JournalEntry::count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'inventory.deleted', 'auditable_id' => $phone->id]);
        $this->assertEqualsWithDelta(0.0, JournalEntry::all()->sum(fn (JournalEntry $entry) => abs((float) $entry->totalDebit() - (float) $entry->totalCredit())), 0.001);
    }

    public function test_phone_with_a_sale_cannot_be_deleted(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2202));

        app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [['method' => 'CASH', 'amount' => '60000']],
        ], $owner);

        $this->expectException(DomainRuleViolationException::class);
        app(InventoryDeletionService::class)->delete($phone->refresh(), $owner);
    }

    public function test_purchased_phone_cannot_be_deleted_even_when_available(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $variant = $this->phoneVariant();
        $purchase = $this->createPurchase($owner, $this->unitOne, [[
            'product_variant_id' => $variant->id,
            'line_type' => 'PHONE',
            'quantity' => 1,
            'unit_cost' => '50000',
            'imei_1' => $this->validImei(2203),
        ]]);
        $this->receivePurchase($owner, $purchase);
        $phone = SerializedUnit::where('primary_imei', $this->validImei(2203))->sole();

        $this->expectException(DomainRuleViolationException::class);
        app(InventoryDeletionService::class)->delete($phone, $owner);
    }

    public function test_bulk_delete_only_removes_eligible_manual_phones(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $first = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2204));
        $second = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2205));
        $kept = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2206));

        app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $kept->id, 'unit_price' => '60000']],
            'payments' => [['method' => 'CASH', 'amount' => '60000']],
        ], $owner);

        Livewire::actingAs($owner)
            ->test(InventoryGrid::class)
            ->set('selectedUnitIds', [(string) $first->id, (string) $second->id, (string) $kept->id])
            ->call('deleteSelectedUnits');

        $this->assertDatabaseMissing('serialized_units', ['id' => $first->id]);
        $this->assertDatabaseMissing('serialized_units', ['id' => $second->id]);
        $this->assertDatabaseHas('serialized_units', ['id' => $kept->id]);
    }
}
