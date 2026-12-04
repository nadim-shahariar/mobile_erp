<?php

declare(strict_types=1);

namespace App\Domain\Purchases;

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\JournalPostingService;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseStatus;
use App\Exceptions\DomainRuleViolationException;
use App\Models\BusinessUnit;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\DocumentNumberService;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Turns stock that was already entered manually (posted to opening equity at
 * its real buying cost) into a supplier bill. The inventory value is left as
 * it is; the equity credit is moved to cash/bank (paid part) and supplier
 * payable (due part), so the supplier balance always uses the actual cost.
 */
class SupplierStockBillService
{
    public function __construct(
        private readonly DocumentNumberService $numbers,
        private readonly ChartOfAccounts $accounts,
        private readonly JournalPostingService $journal,
    ) {}

    public function record(
        int $supplierId,
        BusinessUnit $unit,
        string $total,
        string $paid,
        ?string $method,
        string $key,
        User $actor,
        ?string $note = null,
    ): Purchase {
        abort_unless($actor->can('purchase.approve') && $actor->hasUnitAccess($unit->getKey()), 403);

        return DB::transaction(function () use ($supplierId, $unit, $total, $paid, $method, $key, $actor, $note): Purchase {
            if ($existing = Purchase::where('idempotency_key', $key)->first()) {
                abort_unless($existing->supplier_id === $supplierId && $existing->business_unit_id === $unit->getKey(), 403);

                return $existing;
            }

            $supplier = Supplier::whereKey($supplierId)->lockForUpdate()->firstOrFail();
            $totalMoney = Money::of($total);
            $paidMoney = Money::of($paid);
            $paymentMethod = $paidMoney->isPositive() ? PaymentMethod::tryFrom((string) $method) : null;

            if (! $totalMoney->isPositive() || $paidMoney->isNegative() || $paidMoney->greaterThan($totalMoney)) {
                throw DomainRuleViolationException::message('Paid amount must be between zero and the supplier total.', ['amount' => 'Enter an amount from 0 to '.$totalMoney->amount.'.']);
            }
            if ($paidMoney->isPositive() && ! $paymentMethod) {
                throw DomainRuleViolationException::message('Choose how the supplier was paid.', ['method' => 'Choose a payment method.']);
            }

            $due = $totalMoney->sub($paidMoney);
            $now = BusinessClock::now();
            $purchase = Purchase::create([
                'document_no' => $this->numbers->next('purchase', null, $now),
                'supplier_id' => $supplier->getKey(),
                'business_unit_id' => $unit->getKey(),
                'purchase_date' => $now->toDateString(),
                'status' => PurchaseStatus::Received,
                'subtotal' => $totalMoney->amount,
                'discount_total' => '0.00',
                'other_charges' => '0.00',
                'total' => $totalMoney->amount,
                'paid_amount' => $paidMoney->amount,
                'due_amount' => $due->amount,
                'payment_method' => $paymentMethod?->value,
                'notes' => $note ?? 'Supplier bill for manual stock entry',
                'received_at' => $now,
                'received_by' => $actor->getKey(),
                'created_by' => $actor->getKey(),
                'idempotency_key' => $key,
            ]);

            $lines = [['account_id' => $this->accounts->openingEquity()->getKey(), 'debit' => $totalMoney->amount, 'memo' => 'Stock entry moved to supplier '.$purchase->document_no]];
            if ($paidMoney->isPositive()) {
                $lines[] = ['account_id' => $this->accounts->paymentAccount($unit, $paymentMethod)->getKey(), 'credit' => $paidMoney->amount, 'memo' => 'Supplier paid '.$purchase->document_no];
            }
            if ($due->isPositive()) {
                $lines[] = ['account_id' => $this->accounts->supplierPayable()->getKey(), 'credit' => $due->amount, 'memo' => 'Supplier payable '.$purchase->document_no];
            }
            $entry = $this->journal->post(
                lines: $lines,
                memo: 'Supplier bill '.$purchase->document_no.' · '.$supplier->name,
                entryDate: $purchase->purchase_date,
                sourceKey: 'purchase:'.$purchase->getKey(),
                source: $purchase,
                actor: $actor,
            );
            $purchase->forceFill(['journal_entry_id' => $entry->getKey()])->save();

            AuditLogger::record('purchase.stock_entry_bill', $purchase, [], [
                'supplier_id' => $supplier->getKey(), 'total' => $totalMoney->amount,
                'paid' => $paidMoney->amount, 'due' => $due->amount, 'method' => $paymentMethod?->value,
            ], null, $unit->getKey(), $actor);

            return $purchase;
        });
    }
}
