<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Enums\AccessoryMovementReason;
use App\Enums\ProductType;
use App\Exceptions\DomainRuleViolationException;
use App\Models\AccessoryStockBalance;
use App\Models\ProductVariant;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\DB;

/**
 * Removes an accessory from the active stock list without destroying purchase,
 * sale or movement history. Remaining on-hand quantity is written off through
 * the stock ledger, then the variant (and product when empty) is deactivated.
 */
final class AccessoryDeletionService
{
    public function __construct(private readonly AccessoryStockService $stock) {}

    public function delete(int $variantId, User $actor): void
    {
        abort_unless($actor->can('catalog.manage') && $actor->can('inventory.adjust'), 403);

        DB::transaction(function () use ($variantId, $actor): void {
            $variant = ProductVariant::query()
                ->with('product')
                ->whereHas('product', fn ($query) => $query->where('product_type', ProductType::Accessory->value))
                ->lockForUpdate()
                ->findOrFail($variantId);

            $balances = AccessoryStockBalance::query()
                ->where('product_variant_id', $variant->getKey())
                ->lockForUpdate()
                ->get();

            foreach ($balances as $balance) {
                if ((int) $balance->qty_reserved > 0) {
                    throw DomainRuleViolationException::message(
                        'Release reserved stock before deleting this accessory.',
                        ['delete' => 'This accessory has reserved stock.'],
                    );
                }

                if ((int) $balance->qty_on_hand > 0) {
                    if (! $actor->hasUnitAccess((int) $balance->business_unit_id)) {
                        throw DomainRuleViolationException::message(
                            'You do not have access to the unit where this accessory still has stock.',
                            ['delete' => 'Switch to / gain access to that unit first.'],
                        );
                    }

                    $this->stock->issue(
                        businessUnitId: (int) $balance->business_unit_id,
                        variantId: (int) $variant->getKey(),
                        quantity: (int) $balance->qty_on_hand,
                        reason: AccessoryMovementReason::WriteOff,
                        actor: $actor,
                        note: 'Accessory removed from active stock',
                    );
                }
            }

            $old = ['name' => $variant->product->name, 'sku' => $variant->sku, 'active' => $variant->is_active];
            $variant->update(['is_active' => false]);

            if (! ProductVariant::query()->where('product_id', $variant->product_id)->where('is_active', true)->exists()) {
                $variant->product->update(['is_active' => false]);
            }

            AuditLogger::record(
                'catalog.accessory_archived',
                $variant,
                $old,
                ['active' => false, 'remaining_stock_written_off' => true],
                'Accessory removed from active stock; history retained',
                null,
                $actor,
            );
        });
    }
}
