<?php

namespace App\Livewire\Purchases;

use App\Domain\Purchases\PurchaseLotService;
use App\Enums\PaymentMethod;
use App\Exceptions\DomainRuleViolationException;
use App\Models\Brand;
use App\Models\BusinessUnit;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\PurchaseLot;
use App\Models\Setting;
use App\Models\Supplier;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\UnitContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class PurchaseLots extends Component
{
    public string $search = '';

    public bool $creating = false;

    public string $supplierId = '';

    public string $supplierName = '';

    public string $scanVariantId = '';

    public string $receiveUnitId = '';

    public string $lineFilter = 'PENDING';

    public string $receiptPaymentStatus = 'DUE';

    public string $orderDate = '';

    public string $notes = '';

    public array $rows = [];

    #[Locked]
    public ?int $lotId = null;

    public array $receipt = [];

    public string $paidAmount = '0';

    public string $paymentMethod = 'CASH';

    public string $scan = '';

    public string $scanResult = '';

    public string $cancelReason = '';

    #[Locked]
    public string $receiptKey = '';

    public function mount(): void
    {
        $this->authorize('purchase.view');
        $this->orderDate = BusinessClock::today()->toDateString();
        $this->receiptKey = (string) Str::uuid();
        $this->addLine();
    }

    private function enabled(): void
    {
        abort_unless(Setting::get('features.purchase_lots', true), 403);
    }

    private function lot(): PurchaseLot
    {
        return PurchaseLot::where('business_unit_id', app(UnitContext::class)->requireCurrent(auth()->user())->id)->findOrFail($this->lotId);
    }

    public function addLine(): void
    {
        $this->rows[(string) Str::uuid()] = ['product_variant_id' => '', 'new_model' => false, 'brand_name' => '', 'model_name' => '', 'storage' => '', 'ram' => '', 'country' => '', 'color' => '', 'quantity' => 1, 'expected_selling_price' => '', 'expected_imei' => '', 'unit_cost' => '0', 'pending_reason' => 'Awaiting delivery'];
    }

    public function duplicateLine(string $key): void
    {
        if (isset($this->rows[$key])) {
            $row = $this->rows[$key];
            $row['expected_imei'] = '';
            $this->rows[(string) Str::uuid()] = $row;
        }
    }

    public function removeLine(string $key): void
    {
        unset($this->rows[$key]);
    }

    public function save(): void
    {
        $this->enabled();
        $this->authorize('purchase.create');
        $this->validate(['supplierId' => 'nullable|exists:suppliers,id', 'supplierName' => 'required_without:supplierId|nullable|string|max:180', 'orderDate' => 'required|date', 'notes' => 'nullable|string|max:2000', 'rows' => 'required|array|min:1|max:500', 'rows.*.product_variant_id' => 'nullable|exists:product_variants,id', 'rows.*.quantity' => 'nullable|integer|min:1|max:500', 'rows.*.expected_selling_price' => 'nullable|numeric|min:0|max:999999999', 'rows.*.unit_cost' => 'required|numeric|min:0|max:999999999', 'rows.*.expected_imei' => 'nullable|digits:15', 'rows.*.pending_reason' => 'nullable|string|max:1000']);
        $lot = DB::transaction(function () {
            $id = (int) $this->supplierId;
            if (trim($this->supplierName) !== '') {
                $supplier = Supplier::whereRaw('LOWER(name) = ?', [mb_strtolower(trim($this->supplierName))])->first();
                if (! $supplier) {
                    $this->authorize('supplier.manage');
                    $supplier = Supplier::create(['name' => trim($this->supplierName), 'type' => 'BUSINESS', 'is_active' => true]);
                }
                $id = $supplier->id;
            }

            return app(PurchaseLotService::class)->create($id, $this->rows, $this->orderDate, $this->notes, auth()->user());
        });
        $this->creating = false;
        $this->rows = [];
        $this->addLine();
        $this->openLot($lot->id);
        session()->flash('success', 'Lot order saved. Pending phones are not in stock yet.');
    }

    public function openLot(int $id): void
    {
        $this->enabled();
        $this->authorize('purchase.view');
        $this->lotId = $id;
        $lot = $this->lot()->load('lines.variant');
        $this->receipt = [];
        foreach ($lot->lines as $line) {
            if ($line->status === 'PENDING') {
                $this->receipt[$line->id] = ['selected' => false, 'imei' => $line->expected_imei ?? '', 'battery_health' => '', 'expected_selling_price' => $line->expected_selling_price ?? $line->variant->default_selling_price ?? '', 'pending_reason' => $line->pending_reason ?? ''];
            }
        }
        $this->receiveUnitId = (string) $lot->business_unit_id;
        $this->lineFilter = 'PENDING';
        $this->receiptPaymentStatus = 'DUE';
        $pendingVariants = $lot->lines->where('status', 'PENDING')->pluck('product_variant_id')->unique();
        $this->scanVariantId = $pendingVariants->count() === 1 ? (string) $pendingVariants->first() : '';
        $this->paidAmount = '0';
        $this->cancelReason = '';
        $this->scanResult = '';
        $this->receiptKey = (string) Str::uuid();
        $this->resetErrorBag();
    }

    private function refreshOpenReceipt(): void
    {
        $lot = $this->lot()->load('lines.variant');
        $pending = $lot->lines->where('status', 'PENDING');
        $previous = $this->receipt;
        $this->receipt = [];
        foreach ($pending as $line) {
            $this->receipt[$line->id] = $previous[$line->id] ?? ['selected' => false, 'imei' => $line->expected_imei ?? '', 'battery_health' => '', 'expected_selling_price' => $line->expected_selling_price ?? $line->variant->default_selling_price ?? '', 'pending_reason' => $line->pending_reason ?? ''];
        }
        $variants = $pending->pluck('product_variant_id')->unique();
        if (! $variants->contains((int) $this->scanVariantId)) {
            $this->scanVariantId = $variants->count() === 1 ? (string) $variants->first() : '';
        }
        $this->paidAmount = '0';
        $this->receiptKey = (string) Str::uuid();
        $this->scan = '';
        $this->syncReceiptPayment();
        $this->resetErrorBag();
    }

    public function closeLot(): void
    {
        $this->lotId = null;
        $this->receipt = [];
        $this->scan = '';
        $this->resetErrorBag();
    }

    public function scanImei(): void
    {
        $this->enabled();
        $this->resetErrorBag('scan');
        $this->authorize('purchase.view');
        $line = $this->lot()->lines()->where(fn ($q) => $q->where('expected_imei', trim($this->scan))->orWhere('actual_imei', trim($this->scan)))->first();
        if (! $line) {
            if (! preg_match('/^\d{15}$/', trim($this->scan))) {
                $this->addError('scan', 'Scan or enter a 15 digit IMEI.');

                return;
            }
            foreach ($this->receipt as $id => $entry) {
                if (($entry['imei'] ?? '') === trim($this->scan)) {
                    $this->receipt[$id]['selected'] = true;
                    $this->scanResult = 'Already selected for receipt.';
                    $this->scan = '';
                    $this->syncReceiptPayment();

                    return;
                }
            }
            $candidates = $this->lot()->lines()->where('status', 'PENDING')->whereNull('expected_imei')->when($this->scanVariantId, fn ($q) => $q->where('product_variant_id', $this->scanVariantId))->get();
            if (! $this->scanVariantId && $candidates->pluck('product_variant_id')->unique()->count() > 1) {
                $this->addError('scan', 'Choose the scanning model, then scan this phone again.');

                return;
            }
            $next = $candidates->first(fn ($entry) => empty($this->receipt[$entry->id]['imei']));
            if (! $next) {
                $this->addError('scan', 'No empty pending phone matches this model. Enter IMEI in the correct row or check this lot.');

                return;
            }
            $this->receipt[$next->id]['imei'] = trim($this->scan);
            $this->receipt[$next->id]['selected'] = true;
            $this->scanResult = 'Phone added to receipt. Scan the next phone, then click Add received phones to stock.';
            $this->scan = '';
            $this->syncReceiptPayment();

            return;
        }
        $this->scanResult = $line->status.' — IMEI '.$this->scan;
        if ($line->status === 'PENDING') {
            $this->receipt[$line->id]['selected'] = true;
            $this->receipt[$line->id]['imei'] = trim($this->scan);
        }
        $this->scan = '';
        $this->syncReceiptPayment();
    }

    public function selectedReceiptTotal(): Money
    {
        $total = Money::zero();
        if (! $this->lotId) {
            return $total;
        }
        $ids = array_keys(array_filter($this->receipt, fn ($row) => $row['selected'] ?? false));
        foreach ($this->lot()->lines()->where('status', 'PENDING')->whereIn('id', $ids)->get() as $line) {
            $total = $total->add($line->unit_cost);
        }

        return $total;
    }

    public function selectReadyPhones(): void
    {
        foreach ($this->receipt as &$row) {
            $row['selected'] = ! empty($row['imei']);
        }
        $this->syncReceiptPayment();
    }

    public function updatedReceipt(): void
    {
        $this->syncReceiptPayment();
    }

    public function updatedReceiptPaymentStatus(): void
    {
        $this->syncReceiptPayment();
    }

    private function syncReceiptPayment(): void
    {
        if ($this->receiptPaymentStatus === 'PAID') {
            $this->paidAmount = $this->selectedReceiptTotal()->amount;
        }
        if ($this->receiptPaymentStatus === 'DUE') {
            $this->paidAmount = '0';
        }
    }

    public function receive(): void
    {
        $this->enabled();
        $this->authorize('purchase.approve');
        $this->validate(['receiveUnitId' => ['required', 'integer', Rule::in(auth()->user()->accessibleUnitIds()), Rule::exists('business_units', 'id')->where('is_active', true)], 'paidAmount' => 'required|numeric|min:0|max:999999999', 'paymentMethod' => ['required', Rule::enum(PaymentMethod::class)], 'receipt' => 'array', 'receipt.*.imei' => 'nullable|digits:15', 'receipt.*.expected_selling_price' => 'nullable|numeric|min:0|max:999999999', 'receipt.*.battery_health' => 'nullable|integer|min:0|max:100']);
        $items = array_filter($this->receipt, fn ($r) => $r['selected'] ?? false);
        try {
            $purchase = app(PurchaseLotService::class)->receive($this->lot(), $items, $this->paidAmount, $this->paymentMethod, $this->receiptKey, auth()->user(), (int) $this->receiveUnitId);
        } catch (DomainRuleViolationException $e) {
            $this->addError('receipt', $e->getMessage());

            return;
        }
        $this->refreshOpenReceipt();
        $this->scanResult = 'Received into '.$purchase->businessUnit->name.'. Scan the next phone to continue.';
        $this->dispatch('lot-receipt-saved', lotId: $this->lotId);
        session()->flash('success', 'Selected phones received directly into '.$purchase->businessUnit->name.'. Supplier balance updated in that unit. Continue receiving from this lot.');
    }

    public function saveReasons(): void
    {
        $this->enabled();
        $this->authorize('purchase.create');
        $this->validate(['receipt.*.pending_reason' => 'nullable|string|max:1000']);
        $lot = $this->lot();
        foreach ($this->receipt as $id => $row) {
            $lot->lines()->whereKey($id)->where('status', 'PENDING')->update(['pending_reason' => $row['pending_reason'] ?? null]);
        }
        session()->flash('success', 'Pending reasons saved.');
    }

    public function cancelSelected(): void
    {
        $this->enabled();
        $this->validate(['cancelReason' => 'required|string|max:1000']);
        app(PurchaseLotService::class)->cancel($this->lot(), array_keys(array_filter($this->receipt, fn ($r) => $r['selected'] ?? false)), $this->cancelReason, auth()->user());
        $this->refreshOpenReceipt();
        $this->cancelReason = '';
        session()->flash('success', 'Pending phones cancelled.');
    }

    public function render()
    {
        $this->enabled();
        $unit = app(UnitContext::class)->requireCurrent(auth()->user());
        $lots = PurchaseLot::where('business_unit_id', $unit->id)->with('supplier')->withCount(['lines', 'lines as received_count' => fn ($q) => $q->where('status', 'RECEIVED'), 'lines as pending_count' => fn ($q) => $q->where('status', 'PENDING'), 'lines as cancelled_count' => fn ($q) => $q->where('status', 'CANCELLED')]);
        if (trim($this->search) !== '') {
            $term = '%'.trim($this->search).'%';
            $lots->where(fn ($q) => $q->where('lot_no', 'like', $term)->orWhereHas('supplier', fn ($q) => $q->where('name', 'like', $term))->orWhereHas('lines', fn ($l) => $l->where('expected_imei', 'like', $term)->orWhere('actual_imei', 'like', $term)));
        }

        return view('livewire.purchases.lots', ['receiptUnits' => BusinessUnit::active()->whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get(), 'receivingUnit' => BusinessUnit::active()->whereIn('id', auth()->user()->accessibleUnitIds())->find((int) $this->receiveUnitId), 'lots' => $lots->latest()->limit(100)->get(), 'lot' => $this->lotId ? $this->lot()->load('lines.variant.product.brand', 'lines.purchase.businessUnit', 'supplier') : null, 'selectedReceiptTotal' => $this->selectedReceiptTotal(), 'modelNames' => Product::phones()->where('is_active', true)->orderBy('name')->pluck('name')->unique(), 'brandNames' => Brand::orderBy('name')->pluck('name'), 'suppliers' => Supplier::where('is_active', true)->orderBy('name')->get(), 'variants' => ProductVariant::where('is_active', true)->whereHas('product', fn ($q) => $q->where('product_type', 'PHONE'))->with('product.brand')->get()]);
    }
}
