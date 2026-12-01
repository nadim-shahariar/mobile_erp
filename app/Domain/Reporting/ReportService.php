<?php

declare(strict_types=1);

namespace App\Domain\Reporting;

use App\Enums\PurchaseStatus;
use App\Enums\SaleStatus;
use App\Models\AccessoryStockBalance;
use App\Models\BusinessUnit;
use App\Models\CustomerPayment;
use App\Models\Expense;
use App\Models\InventoryCycle;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\SerializedUnit;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\BusinessClock;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Read-only operational reports built from posted documents and stock rows. */
final class ReportService
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: string, 3: string} */
    public function range(string $period, string $from, string $to): array
    {
        $today = BusinessClock::today();
        [$start, $end] = match ($period) {
            'today' => [$today, $today],
            'week' => [$today->startOfWeek(), $today],
            'year' => [$today->startOfYear(), $today],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth(), $today->subMonthNoOverflow()->endOfMonth()],
            'custom' => [$this->parseDate($from, $today), $this->parseDate($to ?: $from, $today)],
            default => [$today->startOfMonth(), $today],
        };

        if ($end->lessThan($start)) {
            [$start, $end] = [$end, $start];
        }

        return [
            BusinessClock::businessDayStartUtc($start),
            BusinessClock::businessDayEndUtc($end),
            $start->toDateString(),
            $end->toDateString(),
        ];
    }

    /** @return list<int> */
    public function scope(User $user, string $unit): array
    {
        $accessible = $user->accessibleUnitIds();
        abort_if($accessible === [], 403);

        if ($unit !== 'all') {
            $id = (int) $unit;
            abort_unless(in_array($id, $accessible, true), 403);

            return [$id];
        }

        return $accessible;
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function summary(array $scope, array $range): array
    {
        [$start, $end, $from, $to] = $range;

        $sales = Sale::query()->whereIn('business_unit_id', $scope)->where('status', SaleStatus::Posted->value)->whereBetween('posted_at', [$start, $end]);
        $salesTotal = Money::of((string) (clone $sales)->sum('grand_total'));
        $salesCount = (int) (clone $sales)->count();
        $cogs = Money::of((string) \DB::table('sale_items')->join('sales', 'sales.id', '=', 'sale_items.sale_id')
            ->whereIn('sales.business_unit_id', $scope)->where('sales.status', SaleStatus::Posted->value)
            ->whereBetween('sales.posted_at', [$start, $end])->sum('sale_items.cost_total'));
        $purchases = Purchase::query()->whereIn('business_unit_id', $scope)->where('status', PurchaseStatus::Received->value)->whereBetween('purchase_date', [$from, $to]);
        $expenses = Expense::query()->whereIn('business_unit_id', $scope)->whereBetween('expense_date', [$from, $to]);
        $collections = CustomerPayment::query()->whereIn('business_unit_id', $scope)->whereBetween('received_at', [$start, $end]);

        return [
            'sales' => $salesTotal,
            'sales_count' => $salesCount,
            'cogs' => $cogs,
            'profit' => $salesTotal->sub($cogs),
            'purchases' => Money::of((string) (clone $purchases)->sum('total')),
            'purchase_count' => (int) (clone $purchases)->count(),
            'expenses' => Money::of((string) (clone $expenses)->sum('amount')),
            'collections' => Money::of((string) (clone $collections)->sum('amount')),
            'dues' => Money::of((string) Sale::query()->whereIn('business_unit_id', $scope)->where('status', SaleStatus::Posted->value)->where('due_total', '>', 0)->sum('due_total')),
            'purchase_dues' => Money::of((string) Purchase::query()->whereIn('business_unit_id', $scope)->where('status', PurchaseStatus::Received->value)->where('due_amount', '>', 0)->sum('due_amount')),
        ];
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function sales(array $scope, array $range): Collection
    {
        [$start, $end] = $range;

        return Sale::query()->with(['customer', 'items'])
            ->whereIn('business_unit_id', $scope)->where('status', SaleStatus::Posted->value)
            ->whereBetween('posted_at', [$start, $end])->latest('posted_at')->limit(3000)->get()
            ->map(function (Sale $sale): array {
                $cost = $sale->items->reduce(fn (Money $sum, $item) => $sum->add((string) $item->cost_total), Money::zero());
                $total = Money::of((string) $sale->grand_total);
                $emi = Money::of((string) $sale->emi_charge);

                return [
                    'date' => BusinessClock::toBusiness($sale->posted_at)?->toDateString() ?? '',
                    'invoice' => $sale->invoice_no,
                    'customer' => $sale->customer?->displayName() ?? 'Walk-in customer',
                    'total' => $total->amount,
                    'paid' => Money::of((string) $sale->paid_total)->amount,
                    'due' => Money::of((string) $sale->due_total)->amount,
                    'cost' => $cost->amount,
                    'profit' => $total->sub($emi)->sub($cost)->amount,
                ];
            });
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function purchases(array $scope, array $range): Collection
    {
        [, , $from, $to] = $range;

        return Purchase::query()->with('supplier')->whereIn('business_unit_id', $scope)
            ->where('status', PurchaseStatus::Received->value)->whereBetween('purchase_date', [$from, $to])
            ->latest('purchase_date')->latest('id')->limit(3000)->get()
            ->map(fn (Purchase $purchase): array => [
                'date' => $purchase->purchase_date->toDateString(),
                'document' => $purchase->document_no,
                'supplier' => $purchase->supplier?->name ?? $purchase->buying_party_name ?? '—',
                'total' => (string) $purchase->total,
                'paid' => (string) $purchase->paid_amount,
                'due' => (string) $purchase->due_amount,
            ]);
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function dues(array $scope, array $range): Collection
    {
        [$start, $end] = $range;

        return Sale::query()->with(['customer', 'paymentSchedules'])->whereIn('business_unit_id', $scope)
            ->where('status', SaleStatus::Posted->value)->where('due_total', '>', 0)
            ->whereBetween('posted_at', [$start, $end])->orderByDesc('due_total')->limit(3000)->get()
            ->map(function (Sale $sale): array {
                $next = $sale->paymentSchedules->where('paid_amount', '<', 'amount')->sortBy('due_date')->first();

                return [
                    'date' => BusinessClock::toBusiness($sale->posted_at)?->toDateString() ?? '',
                    'invoice' => $sale->invoice_no,
                    'customer' => $sale->customer?->displayName() ?? 'Walk-in customer',
                    'phone' => $sale->customer?->phone ?? '—',
                    'due' => (string) $sale->due_total,
                    'next_due' => $next?->due_date?->toDateString(),
                    'next_amount' => $next ? $next->remaining()->amount : null,
                    'overdue' => $next?->due_date?->isPast() ?? false,
                ];
            });
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function expenses(array $scope, array $range): Collection
    {
        [, , $from, $to] = $range;

        return Expense::query()->whereIn('business_unit_id', $scope)->whereBetween('expense_date', [$from, $to])
            ->latest('expense_date')->latest('id')->limit(3000)->get()
            ->map(fn (Expense $expense): array => [
                'date' => $expense->expense_date->toDateString(),
                'document' => $expense->document_no,
                'recipient' => $expense->recipient_name,
                'type' => ucfirst(strtolower($expense->recipient_type)),
                'reason' => $expense->reason,
                'amount' => (string) $expense->amount,
            ]);
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function collections(array $scope, array $range): Collection
    {
        [$start, $end] = $range;

        return CustomerPayment::query()->with(['customer', 'account'])->whereIn('business_unit_id', $scope)
            ->whereBetween('received_at', [$start, $end])->latest('received_at')->limit(3000)->get()
            ->map(fn (CustomerPayment $payment): array => [
                'date' => BusinessClock::toBusiness($payment->received_at)?->toDateString() ?? '',
                'receipt' => $payment->receipt_no,
                'customer' => $payment->customer?->displayName() ?? '—',
                'account' => $payment->account?->name ?? '—',
                'amount' => (string) $payment->amount,
            ]);
    }

    /** @param list<int> $scope @param array{0: CarbonImmutable,1: CarbonImmutable,2: string,3: string} $range */
    public function supplierPayments(array $scope, array $range): Collection
    {
        [$start, $end] = $range;

        return SupplierPayment::query()->with('supplier')->whereIn('business_unit_id', $scope)
            ->whereBetween('created_at', [$start, $end])->latest('id')->limit(3000)->get()
            ->map(fn (SupplierPayment $payment): array => [
                'date' => BusinessClock::toBusiness($payment->created_at)?->toDateString() ?? '',
                'method' => $payment->payment_method,
                'supplier' => $payment->supplier?->name ?? '—',
                'reference' => $payment->reference ?: '—',
                'amount' => (string) $payment->amount,
            ]);
    }

    /** @param list<int> $scope */
    public function stock(array $scope): Collection
    {
        return BusinessUnit::query()->whereIn('id', $scope)->ordered()->get()->map(function ($unit): array {
            $phones = SerializedUnit::query()->where('current_unit_id', $unit->id)->where('current_custody', 'IN_UNIT')->where('sellability_status', 'AVAILABLE')->whereHas('activeCycle');
            $phoneValue = Money::of((string) InventoryCycle::query()->whereNull('closed_at')->whereHas('unit', fn ($q) => $q->where('current_unit_id', $unit->id))->sum('effective_cost_basis'));
            $accessories = AccessoryStockBalance::query()->where('business_unit_id', $unit->id)->selectRaw('COALESCE(SUM(qty_on_hand),0) as qty, COALESCE(SUM(qty_on_hand * average_cost),0) as value')->first();

            return [
                'unit' => $unit->name,
                'phones' => (int) (clone $phones)->count(),
                'phone_value' => $phoneValue->amount,
                'accessory_qty' => (int) ($accessories->qty ?? 0),
                'accessory_value' => (string) ($accessories->value ?? '0'),
            ];
        });
    }

    /** @param Collection<int,array<string,mixed>> $sales @param Collection<int,array<string,mixed>> $purchases @param Collection<int,array<string,mixed>> $expenses @param Collection<int,array<string,mixed>> $collections */
    public function grouped(Collection $sales, Collection $purchases, Collection $expenses, Collection $collections, string $group): array
    {
        $buckets = [];
        $ensure = function (string $key) use (&$buckets): void {
            $buckets[$key] ??= ['label' => $key, 'sales' => '0.00', 'purchases' => '0.00', 'expenses' => '0.00', 'collections' => '0.00', 'profit' => '0.00'];
        };

        foreach ($sales as $row) {
            $key = $this->groupKey($row['date'], $group);
            $ensure($key);
            $buckets[$key]['sales'] = Money::of($buckets[$key]['sales'])->add($row['total'])->amount;
            $buckets[$key]['profit'] = Money::of($buckets[$key]['profit'])->add($row['profit'])->amount;
        }
        foreach ($purchases as $row) {
            $key = $this->groupKey($row['date'], $group);
            $ensure($key);
            $buckets[$key]['purchases'] = Money::of($buckets[$key]['purchases'])->add($row['total'])->amount;
        }
        foreach ($expenses as $row) {
            $key = $this->groupKey($row['date'], $group);
            $ensure($key);
            $buckets[$key]['expenses'] = Money::of($buckets[$key]['expenses'])->add($row['amount'])->amount;
        }
        foreach ($collections as $row) {
            $key = $this->groupKey($row['date'], $group);
            $ensure($key);
            $buckets[$key]['collections'] = Money::of($buckets[$key]['collections'])->add($row['amount'])->amount;
        }

        krsort($buckets);

        return array_values($buckets);
    }

    private function groupKey(string $date, string $group): string
    {
        $business = CarbonImmutable::parse($date, BusinessClock::timezone());

        return match ($group) {
            'month' => $business->format('Y-m'),
            'year' => $business->format('Y'),
            default => $business->format('Y-m-d'),
        };
    }

    private function parseDate(string $value, CarbonImmutable $fallback): CarbonImmutable
    {
        try {
            return CarbonImmutable::createFromFormat('!Y-m-d', $value, BusinessClock::timezone()) ?: $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }
}
