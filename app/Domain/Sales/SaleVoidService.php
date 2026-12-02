<?php

declare(strict_types=1);

namespace App\Domain\Sales;

use App\Domain\Accounting\JournalPostingService;
use App\Domain\Inventory\AccessoryStockService;
use App\Domain\Inventory\StockStateMachine;
use App\Enums\AccessoryMovementReason;
use App\Enums\Custody;
use App\Enums\InventoryEventType;
use App\Enums\LineType;
use App\Enums\SaleStatus;
use App\Enums\Sellability;
use App\Exceptions\DomainRuleViolationException;
use App\Models\InventoryCycle;
use App\Models\JournalEntry;
use App\Models\Sale;
use App\Models\SerializedUnit;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Reverses a posted invoice instead of destroying its audit trail.
 *
 * Stock and handset cycles are restored, sale/adjustment journals and recorded
 * tenders are reversed, and the invoice becomes VOIDED. It disappears from the
 * active invoice list but remains available to authorised audit views.
 */
final class SaleVoidService
{
    public function __construct(
        private readonly StockStateMachine $states,
        private readonly AccessoryStockService $accessories,
        private readonly JournalPostingService $journal,
    ) {}

    public function reason(Sale $sale): ?string
    {
        if ($sale->status !== SaleStatus::Posted) {
            return 'Only a posted invoice can be deleted/voided.';
        }

        $schedules = $sale->paymentSchedules()->get();
        $dueOnlySchedule = $schedules->count() <= 1 && $schedules->every(fn ($schedule) => $schedule->type === 'DUE');

        if ($sale->exchange()->exists() || $sale->externalDelivery()->exists() || ($schedules->isNotEmpty() && ! $dueOnlySchedule) || Money::of((string) $sale->emi_charge)->isPositive()) {
            return 'This invoice has an exchange, delivery, installment or EMI settlement and must be reversed through that workflow.';
        }

        if (Money::of((string) $sale->trade_in_credit)->isPositive() || Money::of((string) $sale->deposit_credit)->isPositive()) {
            return 'This invoice has a trade-in or deposit credit and cannot be deleted here.';
        }

        if (DB::table('payment_allocations')->where('sale_id', $sale->getKey())->exists()) {
            return 'Customer collections are allocated to this invoice. Refund/reverse those receipts first.';
        }

        foreach ($sale->items()->where('line_type', LineType::Phone->value)->get() as $item) {
            $phone = SerializedUnit::query()->find($item->serialized_unit_id);

            if ($phone === null || $phone->current_custody !== Custody::WithCustomer) {
                return 'A handset from this invoice is no longer with the customer. Use the return/repair workflow first.';
            }
        }

        return null;
    }

    public function void(Sale $sale, User $actor, ?string $reason = null): Sale
    {
        Gate::forUser($actor)->authorize('update', $sale);

        return DB::transaction(function () use ($sale, $actor, $reason): Sale {
            $locked = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();

            if (($blocked = $this->reason($locked)) !== null) {
                throw DomainRuleViolationException::message($blocked, ['sale' => $blocked]);
            }

            $locked->load('items');
            $unitId = (int) $locked->business_unit_id;

            // Reverse every journal attached to the invoice, including any
            // later correction entries. The original and correction differ in
            // amount but net to the current invoice totals.
            $entries = JournalEntry::query()
                ->where(fn ($query) => $query->where('source_key', 'sale:'.$locked->getKey())
                    ->orWhere('source_key', 'like', 'sale-correction:'.$locked->getKey().':%'))
                ->orderBy('id')
                ->get();

            if ($entries->isEmpty()) {
                throw DomainRuleViolationException::message('The invoice has no accounting journal to reverse.', ['sale' => 'Journal missing.']);
            }

            foreach ($locked->items as $item) {
                if ($item->line_type === LineType::Phone) {
                    $phone = SerializedUnit::query()->whereKey($item->serialized_unit_id)->lockForUpdate()->firstOrFail();
                    $cycle = InventoryCycle::query()->whereKey($item->inventory_cycle_id)->lockForUpdate()->firstOrFail();

                    if ($cycle->closed_at === null || InventoryCycle::query()->where('serialized_unit_id', $phone->getKey())->whereNull('closed_at')->exists()) {
                        throw DomainRuleViolationException::message('The handset cycle cannot be reopened for this invoice.', ['sale' => 'Handset is no longer in sold state.']);
                    }

                    $cycle->forceFill([
                        'closed_at' => null,
                        'closing_type' => null,
                        'closed_by' => null,
                        'active_cycle_guard' => 1,
                    ])->save();

                    $this->states->transition($phone, Custody::ReturnPendingInspection, null, InventoryEventType::ReturnReceived, $actor, Sellability::Quarantined, 'Invoice '.$locked->invoice_no.' voided/reversed', $locked, ['void_reason' => $reason], 'sale-void:'.$locked->getKey().':unit:'.$phone->getKey().':return', cycle: $cycle);
                    $this->states->transition($phone, Custody::InUnit, $unitId, InventoryEventType::InspectionPassed, $actor, Sellability::Available, 'Returned to stock after invoice void', $locked, ['void_reason' => $reason], 'sale-void:'.$locked->getKey().':unit:'.$phone->getKey().':inspect', cycle: $cycle);
                } else {
                    $this->accessories->receive(
                        businessUnitId: $unitId,
                        variantId: (int) $item->product_variant_id,
                        quantity: (int) $item->quantity,
                        unitCost: (string) $item->unit_cost,
                        reason: AccessoryMovementReason::SaleReturn,
                        actor: $actor,
                        source: $locked,
                        note: 'Returned to stock after invoice void',
                    );
                }
            }

            foreach ($entries as $entry) {
                $this->journal->reverse($entry, 'Void invoice '.$locked->invoice_no, $actor);
            }

            $old = $locked->only(['status', 'grand_total', 'paid_total', 'due_total']);
            $locked->forceFill([
                'status' => SaleStatus::Voided,
                'due_total' => '0.00',
                'paid_total' => '0.00',
            ])->save();

            AuditLogger::record('sale.voided', $locked, $old, ['status' => SaleStatus::Voided->value, 'reason' => $reason], $reason ?? 'Invoice deleted/voided by user', $unitId, $actor);

            return $locked->refresh();
        });
    }
}
