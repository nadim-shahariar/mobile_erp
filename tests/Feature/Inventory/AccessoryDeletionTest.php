<?php

declare(strict_types=1);

namespace Tests\Feature\Inventory;

use App\Domain\Inventory\AccessoryStockService;
use App\Enums\AccessoryMovementReason;
use App\Livewire\Inventory\Accessories;
use App\Models\AccessoryStockBalance;
use App\Models\AccessoryStockMovement;
use App\Models\JournalEntry;
use App\Models\ProductVariant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class AccessoryDeletionTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_accessory_delete_writes_off_stock_archives_variant_and_keeps_history(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $variant = $this->accessoryVariant();
        app(AccessoryStockService::class)->receive(
            $this->unitOne->id,
            $variant->id,
            3,
            '1000',
            AccessoryMovementReason::AdjustmentIn,
            $owner,
            null,
            'Initial stock',
        );

        Livewire::actingAs($owner)
            ->test(Accessories::class)
            ->assertSee($variant->displayName())
            ->call('deleteAccessory', $variant->id)
            ->assertHasNoErrors();

        $this->assertFalse($variant->refresh()->is_active);
        $this->assertFalse($variant->product->refresh()->is_active);
        $this->assertSame(0, (int) AccessoryStockBalance::where('product_variant_id', $variant->id)->sum('qty_on_hand'));
        $this->assertDatabaseHas('accessory_stock_movements', ['product_variant_id' => $variant->id, 'reason' => AccessoryMovementReason::WriteOff->value, 'quantity_delta' => -3]);
        $this->assertGreaterThan(0, AccessoryStockMovement::where('product_variant_id', $variant->id)->where('reason', AccessoryMovementReason::WriteOff->value)->count());
        $this->assertEqualsWithDelta(0.0, JournalEntry::all()->sum(fn (JournalEntry $entry) => abs((float) $entry->totalDebit() - (float) $entry->totalCredit())), 0.001);
    }

    public function test_accessory_with_reserved_stock_cannot_be_deleted(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $variant = $this->accessoryVariant();
        $stock = app(AccessoryStockService::class);
        $stock->receive($this->unitOne->id, $variant->id, 2, '1000', AccessoryMovementReason::AdjustmentIn, $owner, null, 'Initial stock');
        $stock->reserve($this->unitOne->id, $variant->id, 1);

        Livewire::actingAs($owner)
            ->test(Accessories::class)
            ->call('deleteAccessory', $variant->id)
            ->assertHasErrors('delete');

        $this->assertTrue(ProductVariant::findOrFail($variant->id)->is_active);
        $this->assertSame(2, (int) AccessoryStockBalance::where('product_variant_id', $variant->id)->sum('qty_on_hand'));
    }
}
