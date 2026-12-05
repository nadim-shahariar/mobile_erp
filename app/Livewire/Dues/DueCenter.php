<?php

declare(strict_types=1);

namespace App\Livewire\Dues;

use App\Domain\Purchases\SupplierPaymentService;
use App\Domain\Sales\CustomerPaymentService;
use App\Enums\PaymentMethod;
use App\Enums\PurchaseStatus;
use App\Enums\SaleStatus;
use App\Exceptions\ErpException;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\UnitContext;
use Illuminate\Contracts\View\View;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * One screen for money owed: collect customer dues and pay supplier dues in
 * the active branch. Posting is delegated to the existing payment services.
 */
#[Layout('layouts.app')]
class DueCenter extends Component
{
    use WithPagination;

    private const TABS = ['customers', 'suppliers', 'collections', 'payments'];

    #[Url(as: 'from')]
    public string $from = '';

    #[Url(as: 'to')]
    public string $to = '';

    #[Url(as: 'method')]
    public string $methodFilter = '';

    #[Url(as: 'tab')]
    public string $tab = 'customers';

    #[Url(as: 'q')]
    public string $search = '';

    /** 'customer' or 'supplier' while the payment dialog is open. */
    #[Locked]
    public ?string $partyType = null;

    #[Locked]
    public ?int $partyId = null;

    #[Locked]
    public string $paymentKey = '';

    public string $amount = '';

    public string $method = 'CASH';

    public string $reference = '';

    public string $notes = '';

    public string $saleId = '';

    public function mount(): void
    {
        abort_unless($this->canCollect() || $this->canPay(), 403);
        if (! $this->tabAllowed($this->tab)) {
            $this->tab = $this->canCollect() ? 'customers' : 'suppliers';
        }
    }

    private function canCollect(): bool
    {
        return auth()->user()->can('payment.collect');
    }

    private function canPay(): bool
    {
        return auth()->user()->can('purchase.approve') && (bool) Setting::get('features.supplier_accounts', true);
    }

    private function tabAllowed(string $tab): bool
    {
        return in_array($tab, self::TABS, true)
            && (in_array($tab, ['customers', 'collections'], true) ? $this->canCollect() : $this->canPay());
    }

    public function setTab(string $tab): void
    {
        if ($this->tabAllowed($tab)) {
            $this->tab = $tab;
            $this->search = '';
            $this->methodFilter = '';
            $this->resetPage();
        }
    }

    /** Open the history tab filtered to one customer or supplier. */
    public function showHistory(string $type, string $name): void
    {
        $this->setTab($type === 'supplier' ? 'payments' : 'collections');
        $this->search = $name;
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'from', 'to', 'methodFilter'], true)) {
            $this->resetPage();
        }
    }

    public function clearFilters(): void
    {
        $this->search = '';
        $this->from = '';
        $this->to = '';
        $this->methodFilter = '';
        $this->resetPage();
    }

    /** @return array{0: ?Carbon, 1: ?Carbon} UTC bounds of the chosen business-day range */
    private function range(): array
    {
        $zone = config('erp.timezone');
        $parse = fn (string $value, bool $end) => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)
            ? ($end ? Carbon::parse($value, $zone)->endOfDay() : Carbon::parse($value, $zone)->startOfDay())->utc()
            : null;

        return [$parse($this->from, false), $parse($this->to, true)];
    }

    private function collectionHistory(int $unitId): array
    {
        [$from, $to] = $this->range();
        $term = trim($this->search);
        $method = PaymentMethod::tryFrom($this->methodFilter);
        $query = CustomerPayment::query()->where('business_unit_id', $unitId)
            ->when($from, fn ($q) => $q->where('received_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('received_at', '<=', $to))
            ->when($method, fn ($q) => $q->whereHas('account', fn ($a) => $a->where('type', $method->accountType())))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('receipt_no', 'like', "%{$term}%")->orWhere('reference', 'like', "%{$term}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%")->orWhere('business_name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%"))));

        return [
            'rows' => (clone $query)->with(['customer', 'account', 'receiver', 'allocations.sale'])->orderByDesc('received_at')->orderByDesc('id')->paginate(25, pageName: 'collectionsPage'),
            'total' => Money::of((string) (clone $query)->sum('amount')),
            'count' => (clone $query)->count(),
        ];
    }

    private function supplierHistory(int $unitId): array
    {
        [$from, $to] = $this->range();
        $term = trim($this->search);
        $method = PaymentMethod::tryFrom($this->methodFilter);
        $matchesSupplier = fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%");

        $payments = SupplierPayment::query()->with(['supplier', 'creator'])->where('business_unit_id', $unitId)
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to))
            ->when($method, fn ($q) => $q->where('payment_method', $method->value))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('reference', 'like', "%{$term}%")->orWhereHas('supplier', $matchesSupplier)))
            ->get();
        $billNumbers = Purchase::whereIn('id', $payments->flatMap(fn ($p) => array_keys($p->allocations ?? []))->unique())->pluck('document_no', 'id');
        $rows = $payments->map(fn (SupplierPayment $p) => [
            'key' => 'sp-'.$p->id, 'at' => $p->created_at, 'kind' => 'Due payment', 'party' => $p->supplier?->name ?? '—',
            'amount' => (string) $p->amount, 'method' => PaymentMethod::tryFrom((string) $p->payment_method)?->label() ?? '—',
            'reference' => $p->reference, 'by' => $p->creator?->name,
            'bills' => collect($p->allocations ?? [])->map(fn ($amount, $id) => ($billNumbers[$id] ?? '#'.$id).' ('.$amount.')')->implode(', '),
        ]);

        // Money paid when the bill itself was recorded (purchase or stock-entry popup):
        // paid_amount minus whatever later due payments allocated to that bill.
        $allocated = [];
        SupplierPayment::where('business_unit_id', $unitId)->pluck('allocations')->each(function ($allocations) use (&$allocated) {
            foreach ((is_array($allocations) ? $allocations : (json_decode((string) $allocations, true) ?: [])) as $id => $amount) {
                $allocated[$id] = Money::of($allocated[$id] ?? '0')->add((string) $amount)->amount;
            }
        });
        $upfront = Purchase::query()->with(['supplier', 'creator'])->where('business_unit_id', $unitId)
            ->where('status', PurchaseStatus::Received->value)->whereNotNull('supplier_id')->where('paid_amount', '>', 0)
            ->when($from, fn ($q) => $q->where('received_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('received_at', '<=', $to))
            ->when($method, fn ($q) => $q->where('payment_method', $method->value))
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('document_no', 'like', "%{$term}%")->orWhereHas('supplier', $matchesSupplier)))
            ->get()
            ->map(function (Purchase $purchase) use ($allocated) {
                $paidNow = Money::of((string) $purchase->paid_amount)->sub($allocated[$purchase->id] ?? '0');

                return $paidNow->isPositive() ? [
                    'key' => 'pu-'.$purchase->id, 'at' => $purchase->received_at ?? $purchase->created_at, 'kind' => 'Paid with bill',
                    'party' => $purchase->supplier?->name ?? '—', 'amount' => $paidNow->amount,
                    'method' => PaymentMethod::tryFrom(strtoupper((string) $purchase->payment_method))?->label() ?? '—',
                    'reference' => $purchase->reference, 'by' => $purchase->creator?->name, 'bills' => $purchase->document_no,
                ] : null;
            })->filter();

        /** @var Collection<int, array> $all */
        $all = $rows->concat($upfront)->sortByDesc(fn ($row) => optional($row['at'])->timestamp ?? 0)->values();
        $page = LengthAwarePaginator::resolveCurrentPage('paymentsPage');
        $paginator = new LengthAwarePaginator($all->forPage($page, 25)->values(), $all->count(), 25, $page, ['pageName' => 'paymentsPage', 'path' => LengthAwarePaginator::resolveCurrentPath()]);

        return [
            'rows' => $paginator,
            'total' => $all->reduce(fn (Money $sum, $row) => $sum->add($row['amount']), Money::zero()),
            'count' => $all->count(),
        ];
    }

    private function unit()
    {
        return app(UnitContext::class)->requireCurrent(auth()->user());
    }

    private function customerDue(int $customerId, ?int $saleId = null): Money
    {
        return Money::of((string) Sale::where('customer_id', $customerId)->where('business_unit_id', $this->unit()->id)
            ->where('status', SaleStatus::Posted->value)->when($saleId, fn ($q) => $q->whereKey($saleId))->sum('due_total'));
    }

    private function supplierDue(int $supplierId): Money
    {
        return Money::of((string) Purchase::where('supplier_id', $supplierId)->where('business_unit_id', $this->unit()->id)
            ->where('status', PurchaseStatus::Received->value)->sum('due_amount'));
    }

    public function openCustomer(int $customerId): void
    {
        abort_unless($this->canCollect(), 403);
        Customer::findOrFail($customerId);
        $due = $this->customerDue($customerId);
        if (! $due->isPositive()) {
            session()->flash('error', 'This customer has no due in this branch.');

            return;
        }
        $this->openDialog('customer', $customerId, $due);
    }

    public function openSupplier(int $supplierId): void
    {
        abort_unless($this->canPay(), 403);
        Supplier::findOrFail($supplierId);
        $due = $this->supplierDue($supplierId);
        if (! $due->isPositive()) {
            session()->flash('error', 'Nothing is due to this supplier in this branch.');

            return;
        }
        $this->openDialog('supplier', $supplierId, $due);
    }

    private function openDialog(string $type, int $id, Money $due): void
    {
        $this->partyType = $type;
        $this->partyId = $id;
        $this->paymentKey = (string) Str::uuid();
        $this->amount = $due->amount;
        $this->method = PaymentMethod::Cash->value;
        $this->reference = '';
        $this->notes = '';
        $this->saleId = '';
        $this->resetErrorBag();
    }

    public function updatedSaleId(): void
    {
        if ($this->partyType === 'customer' && $this->partyId) {
            $this->amount = $this->customerDue($this->partyId, filled($this->saleId) ? (int) $this->saleId : null)->amount;
        }
    }

    public function fillFullDue(): void
    {
        if ($this->partyType === 'customer' && $this->partyId) {
            $this->amount = $this->customerDue($this->partyId, filled($this->saleId) ? (int) $this->saleId : null)->amount;
        } elseif ($this->partyType === 'supplier' && $this->partyId) {
            $this->amount = $this->supplierDue($this->partyId)->amount;
        }
    }

    public function closeDialog(): void
    {
        $this->partyType = null;
        $this->partyId = null;
        $this->paymentKey = '';
        $this->resetErrorBag();
    }

    public function savePayment(CustomerPaymentService $customers, SupplierPaymentService $suppliers): void
    {
        if (! $this->partyType || ! $this->partyId) {
            return;
        }
        $unit = $this->unit();
        $this->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999'],
            'method' => ['required', Rule::enum(PaymentMethod::class)],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'saleId' => ['nullable', 'integer', Rule::exists('sales', 'id')->where('customer_id', $this->partyId)->where('business_unit_id', $unit->id)],
        ]);

        try {
            if ($this->partyType === 'customer') {
                abort_unless($this->canCollect(), 403);
                $customer = Customer::findOrFail($this->partyId);
                $payment = $customers->collect(
                    customer: $customer, unit: $unit, method: PaymentMethod::from($this->method),
                    amount: Money::of($this->amount), reference: $this->reference ?: null, notes: $this->notes ?: null,
                    actor: auth()->user(), idempotencyKey: $this->paymentKey,
                    saleId: filled($this->saleId) ? (int) $this->saleId : null,
                );
                $message = 'Collected '.config('erp.currency.symbol').number_format((float) $payment->amount, 2).' from '.$customer->displayName().' · receipt '.$payment->receipt_no.'.';
            } else {
                abort_unless($this->canPay(), 403);
                $supplier = Supplier::findOrFail($this->partyId);
                $payment = $suppliers->pay($supplier->id, Money::of($this->amount)->amount, $this->method, $this->paymentKey, auth()->user(), $this->reference ?: null);
                $message = 'Paid '.config('erp.currency.symbol').number_format((float) $payment->amount, 2).' to '.$supplier->name.'. Oldest unpaid bills were settled first.';
            }
        } catch (ErpException $exception) {
            $this->addError('amount', $exception->errors()['amount'] ?? $exception->getMessage());

            return;
        } catch (ValidationException $exception) {
            $this->addError('amount', collect($exception->errors())->flatten()->first() ?? 'Check the amount.');

            return;
        }

        $this->closeDialog();
        session()->flash('success', $message);
    }

    public function render(): View
    {
        $unit = $this->unit();
        $term = trim($this->search);
        $currency = config('erp.currency.symbol');

        $customerRows = collect();
        $supplierRows = collect();
        $receivable = Money::of((string) Sale::where('business_unit_id', $unit->id)->where('status', SaleStatus::Posted->value)->whereNotNull('customer_id')->sum('due_total'));
        $payable = $this->canPay()
            ? Money::of((string) Purchase::where('business_unit_id', $unit->id)->where('status', PurchaseStatus::Received->value)->whereNotNull('supplier_id')->sum('due_amount'))
            : Money::zero();

        if ($this->tab === 'customers') {
            $customerRows = Sale::query()
                ->select('customer_id', DB::raw('SUM(due_total) as due'), DB::raw('COUNT(*) as invoices'), DB::raw('MIN(posted_at) as oldest'))
                ->where('business_unit_id', $unit->id)->where('status', SaleStatus::Posted->value)
                ->whereNotNull('customer_id')->where('due_total', '>', 0)
                ->when($term !== '', fn ($q) => $q->whereHas('customer', fn ($c) => $c->where('name', 'like', "%{$term}%")->orWhere('business_name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
                ->groupBy('customer_id')->orderByDesc('due')->limit(200)->get();
            $customers = Customer::whereIn('id', $customerRows->pluck('customer_id'))->get()->keyBy('id');
            $customerRows->each(fn ($row) => $row->setRelation('customer', $customers->get($row->customer_id)));
        } elseif ($this->canPay()) {
            $supplierRows = Purchase::query()
                ->select('supplier_id', DB::raw('SUM(due_amount) as due'), DB::raw('SUM(total) as billed'), DB::raw('COUNT(*) as bills'), DB::raw('MIN(purchase_date) as oldest'))
                ->where('business_unit_id', $unit->id)->where('status', PurchaseStatus::Received->value)
                ->whereNotNull('supplier_id')->where('due_amount', '>', 0)
                ->when($term !== '', fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")))
                ->groupBy('supplier_id')->orderByDesc('due')->limit(200)->get();
            $suppliers = Supplier::whereIn('id', $supplierRows->pluck('supplier_id'))->get()->keyBy('id');
            $supplierRows->each(fn ($row) => $row->setRelation('supplier', $suppliers->get($row->supplier_id)));
        }

        $history = match ($this->tab) {
            'collections' => $this->collectionHistory($unit->id),
            'payments' => $this->supplierHistory($unit->id),
            default => null,
        };
        $today = BusinessClock::now()->startOfDay()->utc();
        $dialogParty = match ($this->partyType) {
            'customer' => Customer::find($this->partyId),
            'supplier' => Supplier::find($this->partyId),
            default => null,
        };

        return view('livewire.dues.due-center', [
            'unit' => $unit,
            'currency' => $currency,
            'canCollect' => $this->canCollect(),
            'canPay' => $this->canPay(),
            'receivable' => $receivable,
            'payable' => $payable,
            'collectedToday' => Money::of((string) CustomerPayment::where('business_unit_id', $unit->id)->where('received_at', '>=', $today)->sum('amount')),
            'paidToday' => Money::of((string) SupplierPayment::where('business_unit_id', $unit->id)->where('created_at', '>=', $today)->sum('amount')),
            'customerRows' => $customerRows,
            'supplierRows' => $supplierRows,
            'recentCollections' => $this->canCollect() ? CustomerPayment::with('customer')->where('business_unit_id', $unit->id)->latest('received_at')->limit(8)->get() : collect(),
            'recentPayments' => $this->canPay() ? SupplierPayment::with('supplier')->where('business_unit_id', $unit->id)->latest()->limit(8)->get() : collect(),
            'dialogParty' => $dialogParty,
            'dialogDue' => match ($this->partyType) {
                'customer' => $this->customerDue((int) $this->partyId),
                'supplier' => $this->supplierDue((int) $this->partyId),
                default => Money::zero(),
            },
            'dialogInvoices' => $this->partyType === 'customer'
                ? Sale::where('customer_id', $this->partyId)->where('business_unit_id', $unit->id)->where('status', SaleStatus::Posted->value)->where('due_total', '>', 0)->orderBy('posted_at')->get()
                : collect(),
            'dialogBills' => $this->partyType === 'supplier'
                ? Purchase::where('supplier_id', $this->partyId)->where('business_unit_id', $unit->id)->where('status', PurchaseStatus::Received->value)->where('due_amount', '>', 0)->orderBy('purchase_date')->orderBy('id')->get()
                : collect(),
            'paymentMethods' => PaymentMethod::cases(),
            'history' => $history,
        ]);
    }
}
