<?php

namespace App\Livewire\Inventory;

use App\Domain\Catalog\ProductCategories;
use App\Domain\Inventory\AccessoryDeletionService;
use App\Domain\Inventory\AccessoryStockService;
use App\Enums\AccessoryMovementReason;
use App\Exceptions\ErpException;
use App\Models\AccessoryStockBalance;
use App\Models\AccessoryStockMovement;
use App\Models\ProductVariant;
use App\Models\Purchase;
use App\Models\PurchaseLine;
use App\Models\Supplier;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\UnitContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class Accessories extends Component
{
    use WithPagination;

    public string $search = '';

    public bool $batchOpen = false;

    public int $batchVersion = 0;

    public string $receiptSupplier = '';

    public string $receiptFrom = '';

    public string $receiptTo = '';

    public function openBatch(): void
    {
        $this->authorize('create', Purchase::class);
        $this->batchVersion++;
        $this->batchOpen = true;
    }

    public function closeBatch(): void
    {
        $this->batchOpen = false;
    }

    #[On('accessory-batch-saved')]
    public function batchSaved(int $purchaseId): void
    {
        $purchase = Purchase::where('business_unit_id', $this->unit())->findOrFail($purchaseId);
        $this->batchOpen = false;
        session()->flash('accessoryReceiptSuccess', 'Purchase '.$purchase->document_no.($purchase->status->value === 'RECEIVED' ? ' received. Stock, supplier and payment records updated.' : ' saved as draft. Receive it from Purchases to update stock.'));
    }

    private function validFilterDate(string $date): bool
    {
        $parts = explode('-', $date);

        return count($parts) === 3 && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) && checkdate((int) $parts[1], (int) $parts[2], (int) $parts[0]);
    }

    private function receiptQuery()
    {
        $query = AccessoryStockMovement::where('business_unit_id', $this->unit())->where('quantity_delta', '>', 0);
        if ($this->receiptSupplier === 'none') {
            $query->whereNull('supplier_id')->whereDoesntHaveMorph('source', [PurchaseLine::class], fn ($line) => $line->whereHas('purchase', fn ($p) => $p->whereNotNull('supplier_id')));
        } elseif (ctype_digit($this->receiptSupplier)) {
            $query->where(fn ($q) => $q->where('supplier_id', (int) $this->receiptSupplier)->orWhere(fn ($q) => $q->whereNull('supplier_id')->whereHasMorph('source', [PurchaseLine::class], fn ($line) => $line->whereHas('purchase', fn ($p) => $p->where('supplier_id', (int) $this->receiptSupplier)))));
        }
        foreach ([[$this->receiptFrom, '>='], [$this->receiptTo, '<=']] as [$date,$op]) {
            if (! $this->validFilterDate($date)) {
                continue;
            }
            $query->where(function ($q) use ($date, $op) {
                $q->whereHasMorph('source', [PurchaseLine::class], fn ($line) => $line->whereHas('purchase', fn ($purchase) => $purchase->whereDate('purchase_date', $op, $date)))
                    ->orWhere(fn ($other) => $other->where(fn ($type) => $type->whereNull('source_type')->orWhere('source_type', '!=', (new PurchaseLine)->getMorphClass()))->where('created_at', $op === '>=' ? '>=' : '<', $op === '>=' ? BusinessClock::businessDayStartUtc(Carbon::parse($date, config('erp.timezone'))) : BusinessClock::businessDayStartUtc(Carbon::parse($date, config('erp.timezone'))->addDay())));
            });
        }

        return $query;
    }

    public string $categoryFilter = '';

    public string $categoryName = '';

    #[Locked]
    public ?int $variantId = null;

    #[Locked]
    public ?int $stockVersion = null;

    #[Locked]
    public ?int $editUnitId = null;

    public string $operation = 'ADD';

    public string $quantity = '1';

    public string $cost = '0';

    public string $note = '';

    public string $supplierId = '';

    public string $salePrice = '';

    public string $productName = '';

    public bool $editing = false;

    #[Locked]
    public ?int $historyId = null;

    public function mount(): void
    {
        $this->authorize('inventory.view');
    }

    private function unit(): int
    {
        return app(UnitContext::class)->requireCurrent(auth()->user())->id;
    }

    private function variant(int $id): ProductVariant
    {
        return ProductVariant::with('product')->whereHas('product', fn ($q) => $q->where('product_type', 'ACCESSORY'))->findOrFail($id);
    }

    public function updatedCategoryFilter(): void
    {
        $this->resetPage();
    }

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function openStock(int $id): void
    {
        $this->authorize('inventory.adjust');
        $variant = $this->variant($id);
        $balance = AccessoryStockBalance::where('business_unit_id', $this->unit())->where('product_variant_id', $id)->first();
        $this->variantId = $id;
        $this->stockVersion = (int) ($balance?->version ?? 0);
        $this->editUnitId = $this->unit();
        $this->editing = false;
        $this->operation = 'ADD';
        $this->quantity = '1';
        $this->cost = (string) ($variant->default_purchase_price ?? '0');
        $this->note = '';
        $this->supplierId = '';
        $this->resetErrorBag();
    }

    public function editProduct(int $id): void
    {
        $this->authorize('catalog.manage');
        $variant = $this->variant($id);
        $this->variantId = $id;
        $this->editing = true;
        $this->editUnitId = $this->unit();
        $this->categoryName = $variant->product->category?->name ?? '';
        $this->productName = $variant->product->name;
        $this->salePrice = (string) $variant->default_selling_price;
        $this->resetErrorBag();
    }

    public function close(): void
    {
        $this->variantId = null;
        $this->resetErrorBag();
    }

    public function closeHistory(): void
    {
        $this->historyId = null;
    }

    public function history(int $id): void
    {
        $this->authorize('inventory.view');
        $this->variant($id);
        $this->historyId = $id;
    }

    public function deleteAccessory(int $id, AccessoryDeletionService $deletion): void
    {
        $this->authorize('catalog.manage');

        try {
            $deletion->delete($id, auth()->user());
        } catch (ErpException $exception) {
            $this->addError('delete', $exception->getMessage());

            return;
        }

        $this->variantId = null;
        $this->historyId = null;
        session()->flash('success', 'Accessory removed from active stock. Its purchase/sale history and old records were kept.');
    }

    public function save(): void
    {
        if ($this->editUnitId !== $this->unit()) {
            throw ValidationException::withMessages(['quantity' => 'The active unit changed. Reopen this form.']);
        }
        $variant = $this->variant((int) $this->variantId);
        if ($this->editing) {
            $this->authorize('catalog.manage');
            $this->validate(['categoryName' => 'nullable|string|max:100', 'productName' => 'required|string|max:180', 'salePrice' => 'required|numeric|min:0|max:999999999|decimal:0,2']);
            DB::transaction(function () use ($variant) {
                $before = ['name' => $variant->product->name, 'price' => $variant->default_selling_price];
                $variant->product->update(['name' => $this->productName, 'category_id' => ProductCategories::resolve($this->categoryName, 'ACCESSORY')]);
                $variant->update(['default_selling_price' => $this->salePrice]);
                AuditLogger::record('accessory.details_updated', $variant, $before, ['name' => $this->productName, 'price' => $this->salePrice], null, $this->unit(), auth()->user());
            });
        } else {
            $this->authorize('inventory.adjust');
            $this->validate(['operation' => 'required|in:ADD,REMOVE,COUNT', 'quantity' => 'required|integer|min:0|max:1000000', 'cost' => 'required|numeric|min:0|max:999999999|decimal:0,2', 'note' => 'required|string|max:2000', 'supplierId' => ['nullable', 'integer', Rule::exists('suppliers', 'id')]]);
            try {
                DB::transaction(function () use ($variant) {
                    $service = app(AccessoryStockService::class);
                    $balance = $service->balanceFor($this->unit(), $variant->id);
                    if ($this->stockVersion !== null && (int) $balance->version !== $this->stockVersion) {
                        throw ValidationException::withMessages(['quantity' => 'Stock changed. Close and reopen this form before saving.']);
                    }
                    $delta = match ($this->operation) {
                        'REMOVE' => -(int) $this->quantity,'COUNT' => (int) $this->quantity - (int) $balance->qty_on_hand,default => (int) $this->quantity
                    };
                    if ($delta === 0) {
                        throw ValidationException::withMessages(['quantity' => 'Enter a quantity that changes stock.']);
                    }
                    if ($delta > 0) {
                        $service->receive($this->unit(), $variant->id, $delta, $this->cost, AccessoryMovementReason::AdjustmentIn, auth()->user(), null, $this->note, $this->supplierId ? (int) $this->supplierId : null);
                    } else {
                        $service->adjust($this->unit(), $variant->id, $delta, null, $this->note, auth()->user());
                    }
                });
            } catch (ErpException $e) {
                $this->addError('quantity', $e->getMessage());

                return;
            }
        }
        $this->close();
        session()->flash('success', 'Accessory saved. Stock history and accounts updated.');
    }

    public function render()
    {
        $unit = $this->unit();
        $variants = ProductVariant::with('product.brand')->with(['stockBalances' => fn ($q) => $q->where('business_unit_id', $unit)])->where('is_active', true)->whereHas('product', fn ($q) => $q->where('product_type', 'ACCESSORY')->where('is_active', true))->when($this->search !== '', fn ($q) => $q->where(fn ($q) => $q->where('sku', 'like', '%'.$this->search.'%')->orWhereHas('product', fn ($q) => $q->where('name', 'like', '%'.$this->search.'%'))))->when($this->categoryFilter !== '', fn ($q) => $q->whereHas('product.category', fn ($q) => $q->where('name', $this->categoryFilter)))->orderBy('id', 'desc')->paginate(25);

        $totals = AccessoryStockBalance::where('business_unit_id', $unit)->selectRaw('COALESCE(SUM(qty_on_hand),0) as on_hand, COALESCE(SUM(qty_reserved),0) as reserved, COALESCE(SUM(qty_on_hand * average_cost),0) as value')->first();

        return view('livewire.inventory.accessories', ['receiptQuantity' => (clone $this->receiptQuery())->sum('quantity_delta'), 'receipts' => $this->receiptQuery()->with(['supplier', 'variant.product.brand', 'source' => fn ($morph) => $morph->morphWith([PurchaseLine::class => ['purchase.supplier']])])->latest('id')->limit(100)->get(), 'totals' => $totals, 'variants' => $variants, 'unit' => app(UnitContext::class)->requireCurrent(auth()->user()), 'suppliers' => Supplier::orderBy('name')->get(), 'movements' => $this->historyId ? AccessoryStockMovement::with(['supplier', 'source' => fn ($morph) => $morph->morphWith([PurchaseLine::class => ['purchase.supplier']])])->where('business_unit_id', $unit)->where('product_variant_id', $this->historyId)->latest('id')->limit(100)->get() : collect()]);
    }
}
