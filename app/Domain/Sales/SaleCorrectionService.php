<?php

declare(strict_types=1);

namespace App\Domain\Sales;

use App\Domain\Accounting\ChartOfAccounts;
use App\Domain\Accounting\JournalPostingService;
use App\Enums\CustomerType;
use App\Enums\SaleStatus;
use App\Enums\SaleType;
use App\Exceptions\DomainRuleViolationException;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Corrects invoice prices/discounts/customer/notes after posting.
 *
 * Stock, item identity, tenders and installment schedules are intentionally
 * untouched. The receivable/revenue difference is posted as a balanced
 * adjustment journal, and every correction is audited.
 */
final class SaleCorrectionService
{
    public function __construct(
        private readonly ChartOfAccounts $accounts,
        private readonly JournalPostingService $journal,
    ) {}

    /**
     * @param  array{lines?: array<int|string, array{unit_price?: string|int|float, discount?: string|int|float}>, invoice_discount?: string|int|float|null, customer_id?: int|string|null, notes?: ?string}  $data
     */
    public function update(Sale $sale, array $data, User $actor): Sale
    {
        Gate::forUser($actor)->authorize('update', $sale);

        return DB::transaction(function () use ($sale, $data, $actor): Sale {
            $locked = Sale::query()->whereKey($sale->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== SaleStatus::Posted) {
                throw DomainRuleViolationException::message('Only posted invoices can be corrected.', ['sale' => 'This invoice is not editable.']);
            }

            if ($locked->exchange()->exists() || $locked->externalDelivery()->exists()) {
                throw DomainRuleViolationException::message('Exchange and shop/person delivery invoices must be corrected through their settlement workflow.', ['sale' => 'This invoice has a linked settlement.']);
            }

            $schedules = $locked->paymentSchedules()->get();
            $dueOnlySchedule = $schedules->count() <= 1 && $schedules->every(fn ($schedule) => $schedule->type === 'DUE');

            if (($schedules->isNotEmpty() && ! $dueOnlySchedule) || Money::of((string) $locked->emi_charge)->isPositive()) {
                throw DomainRuleViolationException::message('Installment invoices cannot be edited here. Rebuild the installment schedule through the payment workflow.', ['sale' => 'This invoice has an installment schedule.']);
            }

            if (Money::of((string) $locked->trade_in_credit)->isPositive() || Money::of((string) $locked->deposit_credit)->isPositive()) {
                throw DomainRuleViolationException::message('Trade-in/deposit invoices must be corrected through the exchange or delivery workflow.', ['sale' => 'This invoice has a trade-in or deposit credit.']);
            }

            $locked->load('items');
            $payloadLines = $data['lines'] ?? [];
            $grossSubtotal = Money::zero();
            $lineDiscount = Money::zero();
            $updates = [];
            $pricingChanged = false;

            foreach ($locked->items as $item) {
                $input = $payloadLines[$item->id] ?? $payloadLines[(string) $item->id] ?? [];
                $unitPrice = Money::of($input['unit_price'] ?? (string) $item->unit_price);
                $discount = Money::of($input['discount'] ?? (string) $item->discount);
                $referenceBuy = array_key_exists('reference_buy_price', $input)
                    ? (filled($input['reference_buy_price']) ? Money::of($input['reference_buy_price']) : null)
                    : (filled($item->reference_buy_price) ? Money::of((string) $item->reference_buy_price) : null);
                $base = $unitPrice->mul((int) $item->quantity);
                $lineTotal = $base->sub($discount);

                if ($unitPrice->isNegative() || $discount->isNegative() || $lineTotal->isNegative() || ($referenceBuy?->isNegative() ?? false)) {
                    throw DomainRuleViolationException::message(
                        'Line price/discount is invalid for '.$item->description.'.',
                        ["lines.{$item->id}.unit_price" => 'Discount cannot exceed the line price.'],
                    );
                }

                $grossSubtotal = $grossSubtotal->add($base);
                $lineDiscount = $lineDiscount->add($discount);
                $pricingChanged = $pricingChanged || ! $unitPrice->equals((string) $item->unit_price) || ! $discount->equals((string) $item->discount);
                $updates[] = [$item, $unitPrice, $discount, $lineTotal, $referenceBuy];
            }

            $invoiceDiscount = Money::of($data['invoice_discount'] ?? (string) $locked->invoice_discount_total);

            // Same meaning as SaleService: subtotal is after line discounts. Reports
            // allocate the invoice discount over line totals using this figure.
            $subtotal = $grossSubtotal->sub($lineDiscount);

            if ($invoiceDiscount->isNegative() || $invoiceDiscount->greaterThan($subtotal)) {
                throw DomainRuleViolationException::message('Invoice discount cannot exceed the remaining subtotal.', ['invoice_discount' => 'Reduce the invoice discount.']);
            }

            $pricingChanged = $pricingChanged || ! $invoiceDiscount->equals((string) $locked->invoice_discount_total);

            if ($pricingChanged) {
                $priceWarnings = app(SellingPriceGuard::class)->warnings(
                    array_map(fn (array $update) => ['net' => $update[3], 'cost' => Money::of((string) $update[0]->cost_total)], $updates),
                    $invoiceDiscount,
                );

                if ($priceWarnings !== []) {
                    $index = array_key_first($priceWarnings);
                    $item = $updates[$index][0];

                    throw DomainRuleViolationException::message(
                        $item->description.': '.reset($priceWarnings),
                        ["lines.{$item->id}.unit_price" => 'Price after discounts is below cost.'],
                    );
                }
            }

            $newGrand = $subtotal->sub($invoiceDiscount);
            $paid = Money::of((string) $locked->paid_total);
            $newDue = $newGrand->sub($paid);

            if ($newDue->isNegative()) {
                throw DomainRuleViolationException::message(
                    'The corrected total is less than the amount already paid. Refund or adjust the payment first.',
                    ['sale' => 'Corrected total cannot be below the paid amount.'],
                );
            }

            $customerId = filled($data['customer_id'] ?? null) ? (int) $data['customer_id'] : null;
            $customer = $customerId !== null ? Customer::query()->active()->find($customerId) : null;

            if ($customerId !== null && $customer === null) {
                throw DomainRuleViolationException::message('Choose an active customer.', ['customer_id' => 'Unknown or inactive customer.']);
            }

            if ((int) ($customer?->getKey() ?? 0) !== (int) ($locked->customer_id ?? 0)
                && DB::table('payment_allocations')->where('sale_id', $locked->getKey())->exists()) {
                throw DomainRuleViolationException::message(
                    'This customer has already paid collections against the invoice. Reverse those collections before changing the customer.',
                    ['customer_id' => 'Collections are allocated to this invoice.'],
                );
            }

            if ($newDue->isPositive() && $customer === null) {
                throw DomainRuleViolationException::message('A registered customer is required when the corrected invoice has a due.', ['customer_id' => 'Select a customer or increase the payment.']);
            }

            if ($newDue->isPositive() && $customer !== null) {
                $outstanding = $customer->outstandingBalance();

                if ((int) $locked->customer_id === $customer->getKey()) {
                    $outstanding = $outstanding->sub((string) $locked->due_total);
                }

                if ($customer->type === CustomerType::Shop && Money::of((string) $customer->credit_limit)->isZero()) {
                    throw DomainRuleViolationException::message('This shop has no credit limit configured.', ['customer_id' => 'Set a credit limit or collect the full amount.']);
                }

                if (! Money::of((string) $customer->credit_limit)->isZero() && $outstanding->add($newDue)->greaterThan((string) $customer->credit_limit)) {
                    throw DomainRuleViolationException::message('Customer credit limit exceeded.', ['customer_id' => 'The corrected due exceeds the credit limit.']);
                }
            }

            $oldGrand = Money::of((string) $locked->grand_total);
            $old = $locked->only(['subtotal', 'line_discount_total', 'invoice_discount_total', 'discount_total', 'grand_total', 'paid_total', 'due_total', 'customer_id', 'notes']);
            $old['lines'] = $locked->items->map(fn ($item) => ['id' => $item->id, 'unit_price' => (string) $item->unit_price, 'discount' => (string) $item->discount, 'reference_buy_price' => (string) $item->reference_buy_price, 'line_total' => (string) $item->line_total])->all();

            foreach ($updates as [$item, $unitPrice, $discount, $lineTotal, $referenceBuy]) {
                $item->forceFill([
                    'unit_price' => $unitPrice->amount,
                    'discount' => $discount->amount,
                    'reference_buy_price' => $referenceBuy?->amount,
                    'line_total' => $lineTotal->amount,
                ])->save();
            }

            $nextEditCount = (int) $locked->edit_count + 1;

            $locked->forceFill([
                'subtotal' => $subtotal->amount,
                'line_discount_total' => $lineDiscount->amount,
                'invoice_discount_total' => $invoiceDiscount->amount,
                'discount_total' => $lineDiscount->add($invoiceDiscount)->amount,
                'grand_total' => $newGrand->amount,
                'due_total' => $newDue->amount,
                'customer_id' => $customer?->getKey(),
                'type' => $customer?->type === CustomerType::Shop ? SaleType::Shop : SaleType::Retail,
                'notes' => filled($data['notes'] ?? null) ? trim((string) $data['notes']) : null,
                'edited_at' => BusinessClock::utcNow(),
                'edited_by' => $actor->getKey(),
                'edit_count' => $nextEditCount,
            ])->save();

            if ($dueOnlySchedule && $schedules->first() !== null) {
                $schedule = $schedules->first();
                $schedule->update(['amount' => Money::of((string) $schedule->paid_amount)->add($newDue)->amount]);
            }

            $delta = $newGrand->sub($oldGrand);

            if ($delta->isPositive()) {
                $this->journal->post([
                    ['account_id' => $this->accounts->receivable()->getKey(), 'debit' => $delta->amount, 'memo' => 'Invoice correction due '.$locked->invoice_no],
                    ['account_id' => $this->accounts->salesRevenue()->getKey(), 'credit' => $delta->amount, 'memo' => 'Invoice correction revenue '.$locked->invoice_no],
                ], 'Invoice correction '.$locked->invoice_no, sourceKey: 'sale-correction:'.$locked->getKey().':'.$nextEditCount, source: $locked, actor: $actor);
            } elseif ($delta->isNegative()) {
                $this->journal->post([
                    ['account_id' => $this->accounts->salesRevenue()->getKey(), 'debit' => Money::zero()->sub($delta)->amount, 'memo' => 'Invoice correction revenue '.$locked->invoice_no],
                    ['account_id' => $this->accounts->receivable()->getKey(), 'credit' => Money::zero()->sub($delta)->amount, 'memo' => 'Invoice correction due '.$locked->invoice_no],
                ], 'Invoice correction '.$locked->invoice_no, sourceKey: 'sale-correction:'.$locked->getKey().':'.$nextEditCount, source: $locked, actor: $actor);
            }

            AuditLogger::record(
                'sale.corrected',
                $locked,
                $old,
                $locked->only(['subtotal', 'line_discount_total', 'invoice_discount_total', 'discount_total', 'grand_total', 'paid_total', 'due_total', 'customer_id', 'notes']) + ['edit_count' => $nextEditCount],
                'Posted invoice corrected',
                $locked->business_unit_id,
                $actor,
            );

            return $locked->refresh()->load(['items', 'payments', 'customer', 'businessUnit', 'journalEntry.lines']);
        });
    }
}
