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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * One screen for money owed: collect customer dues and pay supplier dues in
 * the active branch. Posting is delegated to the existing payment services.
 */
#[Layout('layouts.app')]
class DueCenter extends Component
{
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
        if (! in_array($this->tab, ['customers', 'suppliers'], true) || ($this->tab === 'suppliers' && ! $this->canPay())) {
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

    public function setTab(string $tab): void
    {
        if ($tab === 'customers' && $this->canCollect() || $tab === 'suppliers' && $this->canPay()) {
            $this->tab = $tab;
            $this->search = '';
        }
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
        ]);
    }
}
