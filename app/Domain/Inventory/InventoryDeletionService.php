<?php

declare(strict_types=1);

namespace App\Domain\Inventory;

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\JournalPostingService;
use App\Enums\AcquisitionSource;
use App\Enums\Custody;
use App\Exceptions\DomainRuleViolationException;
use App\Models\InventoryCycle;
use App\Models\JournalEntry;
use App\Models\SerializedUnit;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Deletes only a mistaken, never-used manual/opening stock row.
 *
 * Sold, purchased, traded-in, transferred, repaired or delivered handsets keep
 * their financial and IMEI history. Their identity must never be removed just
 * because the UI was clicked; those records are corrected through the proper
 * return/transfer flow instead.
 */
final class InventoryDeletionService
{
    public function __construct(
        private readonly ChartOfAccounts $accounts,
        private readonly JournalPostingService $journal,
    ) {}

    public function reason(SerializedUnit $unit): ?string
    {
        if ($unit->current_custody !== Custody::InUnit || ! $unit->isSellable()) {
            return 'Only an available phone currently in stock can be deleted.';
        }

        $cycles = InventoryCycle::query()->where('serialized_unit_id', $unit->getKey())->get();

        if ($cycles->count() !== 1) {
            return 'This phone has inventory history (a sale, return or second cycle) and cannot be deleted.';
        }

        $cycle = $cycles->first();

        if ($cycle->closed_at !== null || $cycle->cycle_no !== 1 || ! in_array($cycle->source_type, [AcquisitionSource::Adjustment, AcquisitionSource::OpeningBalance, AcquisitionSource::LegacyImport], true)) {
            return 'Only a first manual/opening entry can be deleted. Purchased or traded-in phones have supplier/exchange history; correct or deactivate them instead.';
        }

        if ($this->hasReferences((int) $unit->getKey())) {
            return 'This phone has a sale, transfer, repair, exchange or delivery record and cannot be deleted.';
        }

        return null;
    }

    public function delete(SerializedUnit $unit, User $actor): void
    {
        Gate::forUser($actor)->authorize('delete', $unit);

        DB::transaction(function () use ($unit, $actor): void {
            $locked = SerializedUnit::query()->whereKey($unit->getKey())->lockForUpdate()->firstOrFail();

            if (($reason = $this->reason($locked)) !== null) {
                throw DomainRuleViolationException::message($reason, ['delete' => $reason]);
            }

            $cycle = InventoryCycle::query()->where('serialized_unit_id', $locked->getKey())->lockForUpdate()->firstOrFail();
            $old = $locked->only(['primary_imei', 'secondary_imei', 'product_variant_id', 'current_unit_id', 'current_custody', 'sellability_status']);
            $old['cycle_id'] = $cycle->getKey();
            $old['cost_basis'] = $cycle->effective_cost_basis;

            // A manual opening row owns a real inventory/equity journal. Remove
            // that value from the ledger before removing the stock row.
            $cost = Money::of((string) $cycle->effective_cost_basis);
            if ($cost->isPositive()) {
                $sourceKey = 'intake:unit:'.$locked->getKey();
                $entry = JournalEntry::query()->where('source_key', $sourceKey)->first();

                if ($entry !== null) {
                    $this->journal->reverse($entry, 'Reversal for deleted mistaken handset '.($locked->primaryIdentifier() ?? $locked->getKey()), $actor);
                } elseif ($entry === null) {
                    $this->journal->post([
                        ['account_id' => $this->accounts->openingEquity()->getKey(), 'debit' => $cost->amount, 'memo' => 'Deleted mistaken handset '.($locked->primaryIdentifier() ?? $locked->getKey())],
                        ['account_id' => $this->accounts->handsetInventory()->getKey(), 'credit' => $cost->amount, 'memo' => 'Deleted mistaken handset '.($locked->primaryIdentifier() ?? $locked->getKey())],
                    ], 'Reversal for deleted mistaken handset '.($locked->primaryIdentifier() ?? $locked->getKey()), sourceKey: $sourceKey.':delete', actor: $actor);
                }
            }

            AuditLogger::record('inventory.deleted', $locked, $old, [], 'Mistaken manual stock row deleted', (int) $locked->current_unit_id, $actor);

            // Accessories reference the cycle with RESTRICT, so remove the
            // bundle before the cycle/event rows.
            DB::table('serialized_unit_accessories')->where('serialized_unit_id', $locked->getKey())->delete();
            DB::table('inventory_events')->where('serialized_unit_id', $locked->getKey())->delete();
            DB::table('inventory_cycles')->where('serialized_unit_id', $locked->getKey())->delete();
            $locked->delete();
        });
    }

    private function hasReferences(int $unitId): bool
    {
        foreach ([
            ['sale_items', 'serialized_unit_id'],
            ['stock_transfer_lines', 'serialized_unit_id'],
            ['phone_repairs', 'serialized_unit_id'],
            ['exchanges', 'serialized_unit_id'],
            ['external_deliveries', 'serialized_unit_id'],
        ] as [$table, $column]) {
            if (DB::table($table)->where($column, $unitId)->exists()) {
                return true;
            }
        }

        return false;
    }
}
