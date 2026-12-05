<?php

declare(strict_types=1);

namespace App\Livewire\Pos;

use App\Domain\Exchanges\ExchangeService;
use App\Domain\Inventory\AccessoryStockService;
use App\Domain\Inventory\SerialIdentityService;
use App\Domain\Sales\PaymentScheduleService;
use App\Domain\Sales\SaleService;
use App\Domain\Sales\SellingPriceGuard;
use App\Domain\Transfers\PosUnitTransferService;
use App\Enums\Custody;
use App\Enums\PaymentMethod;
use App\Enums\ProductType;
use App\Enums\Sellability;
use App\Exceptions\ErpException;
use App\Models\AccessoryStockBalance;
use App\Models\Brand;
use App\Models\BusinessUnit;
use App\Models\Customer;
use App\Models\ExternalDelivery;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Models\SerializedUnit;
use App\Models\Setting;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\PosShortcuts;
use App\Support\UnitContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

#[Layout('layouts.pos')]
class PosTerminal extends Component
{
    public string $unitId = '';

    public ?int $customerId = null;

    #[Locked]
    public ?int $focusedPhoneId = null;

    public function scanProduct(): void
    {
        $this->authorize('pos.sell');
        $this->resetErrorBag('phoneSearch');
        $value = trim($this->phoneSearch);
        if ($value === '') {
            return;
        }
        $phone = app(SerialIdentityService::class)->findByImei($value);
        if ($phone && auth()->user()->can('view', $phone)) {
            $this->selectScannedPhone($phone->id);

            return;
        }
        $accessory = ProductVariant::where('is_active', true)->where('sku', $value)->whereHas('product', fn ($q) => $q->where('product_type', 'ACCESSORY'))->first();
        if ($accessory) {
            $this->addAccessory($accessory->id);
            $this->phoneSearch = '';

            return;
        }
        $this->addError('phoneSearch', 'Choose a matching product below, or check the scanned IMEI / SKU.');
    }

    public function selectScannedPhone(int $id): void
    {
        $phone = SerializedUnit::findOrFail($id);
        $this->authorize('view', $phone);
        $this->focusedPhoneId = $phone->id;
        $this->selectedPhoneIds = [];
        $this->resetErrorBag('phoneSearch');
        if ($phone->isSellable() && (int) $phone->current_unit_id === (int) $this->unitId && ! collect($this->lines)->contains(fn ($line) => $line['line_type'] === 'PHONE' && (int) $line['reference_id'] === $phone->id)) {
            $this->addPhone($phone->id);
        }
        $this->phoneSearch = '';
    }

    public function updatedSelectedPhoneIds(): void
    {
        $ids = array_column(array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE'), 'reference_id');
        $first = collect($this->selectedPhoneIds)->first(fn ($id) => in_array((int) $id, $ids, true));
        if ($first) {
            $this->focusedPhoneId = (int) $first;
        }
    }

    private function actionPhone(): ?SerializedUnit
    {
        $id = $this->focusedPhoneId ?? collect($this->lines)->last(fn ($line) => $line['line_type'] === 'PHONE')['reference_id'] ?? null;
        $phone = $id ? SerializedUnit::with('variant.product.brand', 'currentUnit')->find($id) : null;

        return $phone && auth()->user()->can('view', $phone) ? $phone : null;
    }

    public function transferCurrentPhone(): void
    {
        if ($this->selectedPhoneIds !== []) {
            $this->openBatchTransfer();

            return;
        }
        $phone = $this->actionPhone();
        if (! $phone) {
            $this->addError('phoneSearch', 'Scan or select a phone first.');

            return;
        }
        $this->openUnitTransfer($phone->id);
    }

    public function repairCurrentPhone(): void
    {
        $phone = $this->actionPhone();
        $this->authorize('repair.create');
        if (! $phone || ! $phone->isSellable() || (int) $phone->current_unit_id !== (int) $this->unitId) {
            $this->addError('phoneSearch', 'Scan an available phone in this unit first.');

            return;
        }
        $this->dispatch('open-phone-repair', phoneId: $phone->id);
    }

    public function returnScannedRepair(): void
    {
        $this->authorize('repair.receive');
        $phone = $this->actionPhone();
        if (! $phone || $phone->current_custody !== Custody::AtRepairVendor) {
            $this->addError('phoneSearch', 'Scan a phone that is in repair.');

            return;
        }
        $this->dispatch('open-repair-return', phoneId: $phone->id);
    }

    public function openScannedPhoneActions(): void
    {
        $phone = $this->actionPhone();
        if (! $phone) {
            $this->addError('phoneSearch', 'Scan or select a phone first.');

            return;
        }
        $this->dispatch('open-pos-phone-actions', phoneId: $phone->id);
    }

    public function openDeliveryPhone(int $id): void
    {
        $delivery = ExternalDelivery::where('business_unit_id', $this->unitId)->findOrFail($id);
        $this->selectScannedPhone($delivery->serialized_unit_id);
        $this->openScannedPhoneActions();
    }

    public bool $labelsOpen = false;

    public ?int $editingLineIndex = null;

    public string $editSalePrice = '';

    public string $editReferenceBuyPrice = '';

    public function openLineEditor(int $index): void
    {
        $this->authorize('pos.sell');
        abort_unless(isset($this->lines[$index]), 422);
        $this->editingLineIndex = $index;
        $this->editSalePrice = (string) ($this->lines[$index]['unit_price'] ?? '');
        $this->editReferenceBuyPrice = (string) ($this->lines[$index]['reference_buy_price'] ?? '');
        $this->resetErrorBag('editSalePrice');
        $this->resetErrorBag('editReferenceBuyPrice');
    }

    public function saveLineEditor(): void
    {
        $this->authorize('pos.sell');
        $this->validate([
            'editSalePrice' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'editReferenceBuyPrice' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
        ]);

        $index = $this->editingLineIndex;

        if ($index === null || ! isset($this->lines[$index])) {
            $this->editingLineIndex = null;

            return;
        }

        $this->lines[$index]['unit_price'] = Money::of($this->editSalePrice)->amount;
        $this->lines[$index]['reference_buy_price'] = filled($this->editReferenceBuyPrice) ? Money::of($this->editReferenceBuyPrice)->amount : '';
        $this->editingLineIndex = null;
        $this->editSalePrice = '';
        $this->editReferenceBuyPrice = '';
        $this->syncExchangeSettlement();
        $this->resetErrorBag('sale');
    }

    public function cancelLineEditor(): void
    {
        $this->editingLineIndex = null;
        $this->editSalePrice = '';
        $this->editReferenceBuyPrice = '';
        $this->resetErrorBag('editSalePrice');
        $this->resetErrorBag('editReferenceBuyPrice');
    }

    public function openLabels(): void
    {
        $this->authorize('inventory.view');
        $this->labelsOpen = true;
    }

    private function labelProducts(): array
    {
        $items = [];
        foreach ($this->lines as $line) {
            $key = $line['line_type'].':'.$line['reference_id'];
            $items[$key] = ['type' => $line['line_type'] === 'PHONE' ? 'phones' : 'accessories', 'id' => $line['reference_id'], 'name' => $line['description'], 'identifier' => $line['identifier']];
        }
        if ($phone = $this->actionPhone()) {
            $items['PHONE:'.$phone->id] = ['type' => 'phones', 'id' => $phone->id, 'name' => $phone->displayName(), 'identifier' => $phone->primaryIdentifier()];
        }

        return array_values($items);
    }

    public string $phoneSearch = '';

    public string $accessorySearch = '';

    /** @var list<array<string, mixed>> */
    public array $lines = [];

    /** @var list<array{method: string, amount: string, reference: string}> */
    public array $payments = [];

    #[Locked]
    public int $paymentVersion = 0;

    public string $invoiceDiscount = '0';

    public string $notes = '';

    public string $idempotencyKey = '';

    public bool $customerModalOpen = false;

    public string $customerName = '';

    public string $customerPhone = '';

    public string $customerType = 'PERSON';

    public string $customerCreditLimit = '0';

    public string $customerAddress = '';

    #[Locked]
    public ?string $quickTool = null;

    private function quickTools(): array
    {
        $tools = [
            'lots' => ['Lot orders · receive phones', 'purchase-lots', 'purchase.view'],
            'accessories' => ['Accessories · stock & history', 'accessories.index', 'inventory.view'],
            'stock' => ['All stock', 'inventory.index', 'inventory.view'],
            'new-purchase' => ['Buy / receive stock', 'purchases.create', 'purchase.create'],
            'dues' => ['Due collection & supplier payment', 'dues.index', 'payment.collect'],
            'customers' => ['Customers · collect due', 'customers.index', 'customer.view'],
            'suppliers' => ['Suppliers · pay due', 'suppliers.index', 'supplier.view'],
            'invoices' => ['Sales & invoices', 'sales.index', 'invoice.view'],
            'transfers' => ['Transfer history · print', 'transfers.index', 'stock.transfer.view'],
            'history' => ['IMEI history', 'imei.history', 'inventory.view'],
        ];

        return array_filter($tools, fn ($tool, $key) => auth()->user()->can($tool[2]) && ($key !== 'lots' || Setting::get('features.purchase_lots', true)) && ($key !== 'suppliers' || Setting::get('features.supplier_accounts', true)), ARRAY_FILTER_USE_BOTH);
    }

    public function openQuickTool(string $tool): void
    {
        abort_unless(isset($this->quickTools()[$tool]), 403);
        app(UnitContext::class)->set(auth()->user(), BusinessUnit::active()->findOrFail((int) $this->unitId));
        $this->quickTool = $tool;
    }

    public function closeQuickTool(): void
    {
        $this->quickTool = null;
        $ids = array_column(array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE'), 'reference_id');
        $available = SerializedUnit::whereIn('id', $ids)->where('current_unit_id', $this->unitId)->where('current_custody', Custody::InUnit->value)->where('sellability_status', Sellability::Available->value)->whereHas('activeCycle')->pluck('id')->all();
        $this->lines = array_values(array_filter($this->lines, fn ($line) => $line['line_type'] !== 'PHONE' || in_array((int) $line['reference_id'], $available, true)));
        $removed = 0;
        $allowNegative = AccessoryStockService::negativeAllowed();
        foreach ($this->lines as $index => &$line) {
            if ($line['line_type'] !== 'ACCESSORY' || $allowNegative) {
                continue;
            }
            $balance = AccessoryStockBalance::where('business_unit_id', (int) $this->unitId)->where('product_variant_id', $line['reference_id'])->first();
            $stock = max(0, (int) ($balance?->qty_on_hand ?? 0) - (int) ($balance?->qty_reserved ?? 0));
            if ($stock === 0) {
                unset($this->lines[$index]);
                $removed++;

                continue;
            }
            $line['stock'] = $stock;
            if ((int) $line['quantity'] > $stock) {
                $line['quantity'] = $stock;
                $removed++;
            }
        }
        unset($line);
        $this->lines = array_values($this->lines);
        $cartIds = array_column(array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE'), 'reference_id');
        $this->selectedPhoneIds = array_values(array_filter($this->selectedPhoneIds, fn ($id) => in_array((int) $id, $cartIds, true)));
        if ($this->focusedPhoneId && in_array($this->focusedPhoneId, $ids, true) && ! in_array($this->focusedPhoneId, $available, true)) {
            $this->focusedPhoneId = null;
        }
        if (count($ids) !== count($available) || $removed) {
            session()->flash('stockRefresh', 'Stock changed while a tool was open. The sale items have been updated; check quantities and payment before posting.');
        }
        $this->syncExchangeSettlement();
        $this->dispatch('quick-tools-closed');
    }

    public bool $stockEntryOpen = false;

    public string $stockEntryMode = 'phone';

    public int $stockEntryVersion = 0;

    public array $selectedPhoneIds = [];

    #[Locked]
    public array $transferPhoneIds = [];

    public bool $unitTransferOpen = false;

    #[Locked]
    public ?int $transferPhoneId = null;

    public string $transferDestination = '';

    #[Locked]
    public string $transferKey = '';

    #[Locked]
    public ?int $lastUnitTransferId = null;

    public function openUnitTransfer(int $phoneId): void
    {
        $this->authorize('stock.transfer.create');
        $this->authorize('stock.transfer.approve');
        abort_unless(auth()->user()->hasUnitAccess((int) $this->unitId), 403);
        $phone = SerializedUnit::findOrFail($phoneId);
        abort_unless((int) $phone->current_unit_id === (int) $this->unitId && $phone->isSellable(), 422);
        $this->transferPhoneId = $phoneId;
        $this->transferPhoneIds = [$phoneId];
        $this->transferDestination = (string) (BusinessUnit::active()->whereIn('id', auth()->user()->accessibleUnitIds())->where('id', '!=', (int) $this->unitId)->ordered()->value('id') ?? '');
        $this->transferKey = (string) Str::uuid();
        $this->transferNotes = '';
        $this->unitTransferOpen = true;
        $this->resetErrorBag('unitTransfer');
    }

    public function selectAllTransferPhones(): void
    {
        $this->selectedPhoneIds = array_values(array_map(fn ($line) => (string) $line['reference_id'], array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE')));
    }

    public function openBatchTransfer(): void
    {
        $this->authorize('stock.transfer.create');
        $this->authorize('stock.transfer.approve');
        if ($this->selectedPhoneIds === []) {
            $this->addError('selectedPhoneIds', 'Select at least one phone from the sale items to transfer.');

            return;
        }
        $this->validate(['selectedPhoneIds' => 'required|array|min:1|max:500', 'selectedPhoneIds.*' => 'required|integer|distinct']);
        $cartIds = array_map(fn ($line) => (int) $line['reference_id'], array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE'));
        $ids = array_values(array_unique(array_map('intval', $this->selectedPhoneIds)));
        abort_unless(array_diff($ids, $cartIds) === [], 422);
        $this->openUnitTransfer($ids[0]);
        $this->transferPhoneIds = $ids;
    }

    public string $transferNotes = '';

    public function transferSelectedPhone(): void
    {
        $this->validate(['transferDestination' => 'required|integer|exists:business_units,id', 'transferNotes' => 'nullable|string|max:2000']);
        try {
            $transfer = app(PosUnitTransferService::class)->move((int) $this->unitId, (int) $this->transferDestination, $this->transferPhoneIds, auth()->user(), $this->transferKey, $this->transferNotes ?: 'Direct transfer from POS');
        } catch (ErpException $e) {
            $this->addError('unitTransfer', $e->getMessage());

            return;
        }
        $this->focusedPhoneId = null;
        $this->selectedPhoneIds = [];
        $this->lastUnitTransferId = $transfer->id;
        $this->unitTransferOpen = false;
        $this->lines = array_values(array_filter($this->lines, fn ($line) => ! ($line['line_type'] === 'PHONE' && in_array((int) $line['reference_id'], $this->transferPhoneIds, true))));
        $this->syncExchangeSettlement();
        session()->flash('success', 'Phone transferred to '.$transfer->toUnit->name.'. Transfer memo is ready to print.');
    }

    #[On('unit-phone-moved')]
    public function removeTransferredPhone(int $phoneId): void
    {
        if ($this->focusedPhoneId === $phoneId) {
            $this->focusedPhoneId = null;
        }
        $phone = SerializedUnit::find($phoneId);
        if (! $phone || (int) $phone->current_unit_id !== (int) $this->unitId) {
            $this->lines = array_values(array_filter($this->lines, fn ($line) => ! ($line['line_type'] === 'PHONE' && (int) $line['reference_id'] === $phoneId)));
            $this->syncExchangeSettlement();
        }
    }

    public function openStockEntry(string $mode = 'phone'): void
    {
        $this->authorize('create', SerializedUnit::class);
        abort_unless(in_array($mode, ['phone', 'product'], true), 422);
        abort_unless(auth()->user()->hasUnitAccess((int) $this->unitId), 403);
        $this->stockEntryMode = $mode;
        $this->stockEntryVersion++;
        $this->stockEntryOpen = true;
    }

    public function closeStockEntry(): void
    {
        $this->stockEntryOpen = false;
    }

    #[On('stock-entry-saved')]
    public function refreshStock(): void
    {
        // Re-render stock search results while retaining the invoice and tender inputs.
    }

    public bool $exchangeModalOpen = false;

    public bool $exchangeEnabled = false;

    public array $incoming = [
        'kind' => 'PHONE', 'primaryImei' => '', 'secondaryImei' => '',
        'brandName' => '', 'modelName' => '', 'country' => '', 'colour' => '',
        'storage' => '', 'ram' => '', 'batteryHealth' => '', 'cycleCount' => '',
        'boxKit' => '', 'conditionGrade' => 'A', 'category' => 'PRE_OWNED',
        'buyingPrice' => '', 'askingPrice' => '', 'notes' => '', 'statusNote' => '',
        'productSku' => '', 'productName' => '', 'inStock' => true,
    ];

    public string $exchangeDirection = 'CUSTOMER';

    public string $exchangeAmount = '0';

    public string $exchangeMethod = 'CASH';

    public array $exchangePayments = [];

    public function addExchangePayment(): void
    {
        if (count($this->exchangePayments) < 20) {
            $this->exchangePayments[] = ['key' => (string) Str::uuid(), 'method' => 'CASH', 'amount' => '', 'reference' => ''];
        }
    }

    public function removeExchangePayment(int $index): void
    {
        unset($this->exchangePayments[$index]);
        $this->exchangePayments = array_values($this->exchangePayments);
        $this->resetErrorBag();
    }

    private function syncExchangeSettlement(): void
    {
        if (! $this->exchangeEnabled) {
            return;
        }
        $buying = (string) ($this->incoming['buyingPrice'] ?? '');
        $buying = preg_match('/^\d+(\.\d+)?$/', $buying) ? $buying : '0';
        $difference = $this->totals()['total']->sub($buying);
        $required = $difference->isNegative() ? Money::zero()->sub($difference) : $difference;
        $previous = Money::of($this->exchangeAmount);
        $this->exchangeDirection = $difference->isPositive() ? 'CUSTOMER' : ($difference->isNegative() ? 'COUNTER' : 'EVEN');
        $this->exchangeAmount = $required->amount;
        if ($this->exchangePayments === [] && $required->isPositive()) {
            $this->exchangePayments = [['key' => (string) Str::uuid(), 'method' => 'CASH', 'amount' => $required->amount, 'reference' => '']];
        } elseif (count($this->exchangePayments) === 1) {
            $value = (string) ($this->exchangePayments[0]['amount'] ?? '');
            if (preg_match('/^\d+(\.\d+)?$/', $value) && Money::of($value)->equals($previous)) {
                $this->exchangePayments[0]['amount'] = $required->amount;
            }
        }
    }

    public function openExchange(): void
    {
        $this->authorize('exchange.create');
        $this->exchangeModalOpen = true;
        $this->resetErrorBag();
    }

    public function updatedIncoming(mixed $value, ?string $path): void
    {
        if ($path === 'primaryImei' || $path === 'secondaryImei') {
            $unit = app(SerialIdentityService::class)->findByImei((string) $value);
            if ($unit && auth()->user()->can('view', $unit)) {
                $variant = $unit->variant;
                $this->incoming = array_merge($this->incoming, [
                    'primaryImei' => $unit->primary_imei ?? '', 'secondaryImei' => $unit->secondary_imei ?? '',
                    'brandName' => $variant->product->brand?->name ?? '', 'modelName' => $variant->product->name,
                    'country' => $variant->country ?? '', 'colour' => $variant->color ?? '',
                    'storage' => $variant->storage ?? '', 'ram' => $variant->ram ?? '',
                    'batteryHealth' => $unit->battery_health === null ? '' : (string) $unit->battery_health,
                    'cycleCount' => $unit->cycle_count === null ? '' : (string) $unit->cycle_count,
                    'boxKit' => $unit->box_kit ?? '', 'conditionGrade' => $unit->condition_grade ?? '',
                    'askingPrice' => $unit->expected_selling_price ?? '', 'category' => $unit->inventory_category ?? 'PRE_OWNED',
                    'notes' => $unit->notes ?? '', 'statusNote' => $unit->status_note ?? '', 'inStock' => true,
                ]);
            }
        }
        if ($path === 'productSku') {
            $variant = ProductVariant::with('product')->where('sku', trim((string) $value))->first();
            if ($variant?->product?->product_type === ProductType::Accessory) {
                $this->incoming['productName'] = $variant->product->name;
                $this->incoming['askingPrice'] = $variant->default_selling_price ?? '';
            }
        }
    }

    public function useExchange(): void
    {
        $this->authorize('exchange.create');
        $rules = [];
        foreach (ExchangeService::incomingRules() as $key => $rule) {
            $rules['incoming.'.$key] = array_map(fn ($r) => is_string($r) ? str_replace('required_if:kind,', 'required_if:incoming.kind,', $r) : $r, $rule);
        }
        $this->validate($rules);

        if (($this->incoming['kind'] ?? 'PHONE') === 'PHONE'
            && blank($this->incoming['primaryImei'] ?? null)
            && blank($this->incoming['secondaryImei'] ?? null)) {
            $this->addError('incoming.primaryImei', 'Enter IMEI 1 or IMEI 2 for the incoming phone.');

            return;
        }

        $wasEnabled = $this->exchangeEnabled;
        $this->exchangeEnabled = true;
        $this->exchangeModalOpen = false;
        $difference = $this->totals()['total']->sub($this->incoming['buyingPrice']);
        $this->exchangeDirection = $difference->isPositive() ? 'CUSTOMER' : ($difference->isNegative() ? 'COUNTER' : 'EVEN');
        $this->exchangeAmount = $difference->isNegative() ? Money::zero()->sub($difference)->amount : $difference->amount;
        if (! $wasEnabled || $this->exchangePayments === []) {
            $this->exchangePayments = $difference->isZero() ? [] : [['key' => (string) Str::uuid(), 'method' => 'CASH', 'amount' => $this->exchangeAmount, 'reference' => '']];
        }
    }

    public function removeExchange(): void
    {
        $this->exchangeEnabled = false;
        $this->resetErrorBag();
    }

    public string $emiRate = '0';

    public string $saleTerms = 'PARTIAL';

    public string $dueClearanceDate = '';

    public string $firstInstallmentDate = '';

    public string $installmentMonths = '';

    public string $monthlyInstallment = '';

    public function updatedSaleTerms(): void
    {
        $this->resetErrorBag();
        if ($this->saleTerms === 'CREDIT') {
            $this->payments = [];
        }
    }

    public function mount(UnitContext $unitContext): void
    {
        $this->authorize('pos.sell');

        $unit = $unitContext->requireCurrent(auth()->user());
        $this->unitId = (string) $unit->getKey();
        $this->payments = [['method' => PaymentMethod::Cash->value, 'amount' => '', 'reference' => '']];
        $this->idempotencyKey = (string) Str::uuid();
        $this->dueClearanceDate = BusinessClock::today()->addMonthNoOverflow()->toDateString();
        $this->firstInstallmentDate = $this->dueClearanceDate;
    }

    public function updatedUnitId(): void
    {
        $unit = BusinessUnit::query()->find((int) $this->unitId);

        if ($unit === null || ! auth()->user()->hasUnitAccess($unit->getKey())) {
            $this->addError('unitId', 'You do not have access to that unit.');
            $this->unitId = '';

            return;
        }

        $this->unitTransferOpen = false;
        $this->transferPhoneId = null;
        $this->transferPhoneIds = [];
        $this->selectedPhoneIds = [];
        $this->lastUnitTransferId = null;
        $this->focusedPhoneId = null;
        $this->stockEntryOpen = false;
        $this->lines = [];
        $this->phoneSearch = '';
        $this->accessorySearch = '';
        $this->payments = [['method' => PaymentMethod::Cash->value, 'amount' => '', 'reference' => '']];
        $this->invoiceDiscount = '0';
        $this->notes = '';
        $this->exchangeEnabled = false;
        $this->exchangeModalOpen = false;
        $this->idempotencyKey = (string) Str::uuid();
        $this->resetErrorBag();
    }

    /** @return list<int> */
    private function cartPhoneIds(): array
    {
        return array_values(array_map(
            fn ($line): int => (int) $line['reference_id'],
            array_filter($this->lines, fn ($line): bool => $line['line_type'] === 'PHONE'),
        ));
    }

    /** @return list<int> */
    private function cartAccessoryIds(): array
    {
        return array_values(array_map(
            fn ($line): int => (int) $line['reference_id'],
            array_filter($this->lines, fn ($line): bool => $line['line_type'] === 'ACCESSORY'),
        ));
    }

    public function addPhone(int $serializedUnitId): void
    {
        $this->authorize('pos.sell');

        $unit = BusinessUnit::query()->find((int) $this->unitId);

        if ($unit === null || ! auth()->user()->hasUnitAccess($unit->id)) {
            $this->addError('phoneSearch', 'Choose a unit first.');

            return;
        }

        $serialized = SerializedUnit::query()
            ->with(['variant.product.brand', 'activeCycle'])
            ->findOrFail($serializedUnitId);

        if (
            (int) $serialized->current_unit_id !== (int) $unit->getKey()
            || $serialized->current_custody !== Custody::InUnit
            || ! $serialized->activeCycle
            || $serialized->sellability_status !== Sellability::Available
        ) {
            $this->addError('phoneSearch', 'That handset is no longer available in this unit.');

            return;
        }

        foreach ($this->lines as $line) {
            if ($line['line_type'] === 'PHONE' && (int) $line['reference_id'] === $serialized->getKey()) {
                $this->addError('phoneSearch', 'That IMEI is already on the invoice.');

                return;
            }
        }

        $price = $serialized->expected_selling_price ?? $serialized->variant?->default_selling_price;

        if ($price === null) {
            $this->addError('phoneSearch', 'No selling price is set for this handset. Set it in inventory first.');

            return;
        }

        $this->focusedPhoneId = $serialized->id;
        $this->lines[] = [
            'line_type' => 'PHONE',
            'reference_id' => $serialized->getKey(),
            'description' => $serialized->displayName(),
            'identifier' => $serialized->primaryIdentifier(),
            'quantity' => 1,
            'stock' => 1,
            'unit_price' => (string) $price,
            'discount' => '0',
            'reference_buy_price' => $serialized->display_buy_price === null ? '' : (string) $serialized->display_buy_price,
        ];

        $this->phoneSearch = '';
        $this->resetErrorBag('phoneSearch');
    }

    public function addAccessory(int $variantId): void
    {
        $this->authorize('pos.sell');

        $unit = BusinessUnit::query()->find((int) $this->unitId);

        if ($unit === null || ! auth()->user()->hasUnitAccess($unit->id)) {
            $this->addError('accessorySearch', 'Choose a unit first.');

            return;
        }

        $variant = ProductVariant::query()->with('product.brand')->findOrFail($variantId);

        if ($variant->product?->product_type !== ProductType::Accessory || ! $variant->is_active || ! $variant->product->is_active) {
            $this->addError('accessorySearch', 'Select an active accessory product.');

            return;
        }

        $balance = AccessoryStockBalance::query()
            ->where('business_unit_id', $unit->getKey())
            ->where('product_variant_id', $variant->getKey())
            ->first();

        $available = $balance === null ? 0 : $balance->qty_on_hand - $balance->qty_reserved;

        $allowNegative = AccessoryStockService::negativeAllowed();

        if ($available < 1 && ! $allowNegative) {
            $this->addError('accessorySearch', 'That accessory has no available stock in this unit.');

            return;
        }

        foreach ($this->lines as $index => $line) {
            if ($line['line_type'] === 'ACCESSORY' && (int) $line['reference_id'] === $variant->getKey()) {
                if (! $allowNegative && $line['quantity'] >= $available) {
                    $this->addError('accessorySearch', "Only {$available} unit(s) available.");

                    return;
                }

                $this->lines[$index]['quantity'] = (int) $line['quantity'] + 1;
                $this->phoneSearch = '';
                $this->accessorySearch = '';

                return;
            }
        }

        if ($variant->default_selling_price === null) {
            $this->addError('accessorySearch', 'No selling price is set for that accessory.');

            return;
        }

        $this->lines[] = [
            'line_type' => 'ACCESSORY',
            'reference_id' => $variant->getKey(),
            'description' => $variant->displayName(),
            'identifier' => $variant->sku,
            'quantity' => 1,
            'stock' => $allowNegative ? null : $available,
            'unit_price' => (string) $variant->default_selling_price,
            'discount' => '0',
            'reference_buy_price' => $variant->display_buy_price === null ? '' : (string) $variant->display_buy_price,
        ];

        $this->phoneSearch = '';
        $this->accessorySearch = '';
        $this->resetErrorBag('accessorySearch');
    }

    public function removeLine(int $index): void
    {
        if ($this->editingLineIndex === $index) {
            $this->cancelLineEditor();
        }

        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $cartIds = array_map(fn ($line) => (int) $line['reference_id'], array_filter($this->lines, fn ($line) => $line['line_type'] === 'PHONE'));
        $this->selectedPhoneIds = array_values(array_filter($this->selectedPhoneIds, fn ($id) => in_array((int) $id, $cartIds, true)));
    }

    public function addPayment(): void
    {
        $remaining = $this->remainingToTender();
        $this->payments[] = ['method' => PaymentMethod::Cash->value, 'amount' => $remaining->isPositive() ? $remaining->amount : '', 'reference' => ''];
    }

    public function selectPaymentMethod(int $index, string $method): void
    {
        if (! isset($this->payments[$index])) {
            return;
        }

        $this->payments[$index]['method'] = $method;
        $amount = (string) ($this->payments[$index]['amount'] ?? '');

        if ($amount === '' || (float) $amount <= 0) {
            $remaining = $this->remainingToTender($index);

            if ($remaining->isPositive()) {
                $this->payments[$index]['amount'] = $remaining->amount;
            }
        }
    }

    private function remainingToTender(?int $ignoreIndex = null): Money
    {
        $paid = Money::zero();

        foreach ($this->payments as $index => $payment) {
            if ($ignoreIndex !== null && (int) $index === $ignoreIndex) {
                continue;
            }

            $amount = (string) ($payment['amount'] ?? '');

            if (is_numeric($amount)) {
                $paid = $paid->add($amount);
            }
        }

        $remaining = $this->totals()['total']->sub($paid);

        return $remaining->isPositive() ? $remaining : Money::zero();
    }

    public function removePayment(int $index): void
    {
        $this->paymentVersion++;
        unset($this->payments[$index]);
        $this->payments = array_values($this->payments);
    }

    public function setExactPayment(string $method): void
    {
        $method = PaymentMethod::tryFrom(strtoupper($method));
        if ($method === null) {
            return;
        }
        $this->saleTerms = 'PARTIAL';
        $amount = $this->totals()['cash_price'];
        $this->paymentVersion++;
        $this->payments = [[
            'method' => $method->value,
            'amount' => $amount->isNegative() ? '0.00' : $amount->amount,
            'reference' => '',
        ]];
        $this->resetErrorBag('payments');
    }

    public function openCustomerModal(): void
    {
        $this->authorize('customer.edit');
        $this->resetErrorBag();
        $this->customerModalOpen = true;
        $this->customerName = '';
        $this->customerPhone = '';
        $this->customerType = 'PERSON';
        $this->customerCreditLimit = '0';
        $this->customerAddress = '';
    }

    public function saveCustomer(): void
    {
        $this->authorize('customer.edit');

        $validated = $this->validate([
            'customerName' => ['required', 'string', 'max:180'],
            'customerPhone' => ['nullable', 'string', 'max:32'],
            'customerType' => ['required', 'in:PERSON,SHOP'],
            'customerCreditLimit' => ['required', 'numeric', 'min:0'],
            'customerAddress' => ['nullable', 'string', 'max:255'],
        ]);

        $existingCustomer = trim($validated['customerPhone']) !== '' ? Customer::active()->where('phone', trim($validated['customerPhone']))->first() : null;
        if ($existingCustomer) {
            $this->customerId = $existingCustomer->id;
            $this->customerModalOpen = false;
            session()->flash('success', 'Existing customer '.$existingCustomer->displayName().' selected.');

            return;
        }
        $customer = Customer::create([
            'type' => $validated['customerType'],
            'name' => $validated['customerName'],
            'phone' => $validated['customerPhone'] ?: null,
            'address' => $validated['customerAddress'] ?: null,
            'credit_limit' => $validated['customerCreditLimit'],
            'is_active' => true,
        ]);

        AuditLogger::record('customer.created', $customer, [], $customer->toArray(), null, (int) $this->unitId, auth()->user());

        $this->customerId = $customer->getKey();
        $this->customerModalOpen = false;
        $this->resetErrorBag();
        session()->flash('success', "Customer {$customer->displayName()} created.");
    }

    public function selectCustomer(mixed $customerId): void
    {
        $this->customerId = ($customerId === '' || $customerId === null) ? null : (int) $customerId;
        $this->resetErrorBag(['customerId', 'customer_id', 'exchange']);
    }

    public function complete(SaleService $sales): void
    {
        $this->authorize('pos.sell');
        $this->resetErrorBag();
        $this->syncExchangeSettlement();

        $validated = $this->validate([
            'emiRate' => [Rule::excludeIf($this->saleTerms !== 'INSTALLMENT' || $this->exchangeEnabled), 'required', 'numeric', 'decimal:0,2', 'between:0,100'],
            'installmentMonths' => [Rule::excludeIf($this->saleTerms !== 'INSTALLMENT' || $this->exchangeEnabled), 'required', 'integer', 'between:1,120'],
            'saleTerms' => ['required', 'in:PARTIAL,CREDIT,INSTALLMENT'],
            'unitId' => ['required', 'integer', Rule::in(auth()->user()->accessibleUnitIds())],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.line_type' => ['required', 'in:PHONE,ACCESSORY'],
            'lines.*.reference_id' => ['required', 'integer'],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0'],
            'lines.*.discount' => ['nullable', 'numeric', 'min:0'],
            'lines.*.reference_buy_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'payments' => [Rule::excludeIf($this->exchangeEnabled), 'array'],
            'payments.*.method' => ['required', Rule::in(array_column(PaymentMethod::cases(), 'value'))],
            'payments.*.amount' => ['nullable', 'numeric', 'min:0'],
            'payments.*.reference' => ['nullable', 'string', 'max:120'],
            'invoiceDiscount' => ['nullable', 'numeric', 'min:0'],
            'customerId' => ['nullable', 'integer', Rule::exists('customers', 'id')->where('is_active', true)],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $items = [];

        foreach ($validated['lines'] as $line) {
            $items[] = $line['line_type'] === 'PHONE'
                ? [
                    'line_type' => 'PHONE',
                    'serialized_unit_id' => (int) $line['reference_id'],
                    'unit_price' => (string) $line['unit_price'],
                    'discount' => (string) ($line['discount'] ?: '0'),
                    'reference_buy_price' => filled($line['reference_buy_price'] ?? null) ? (string) $line['reference_buy_price'] : null,
                ]
                : [
                    'line_type' => 'ACCESSORY',
                    'product_variant_id' => (int) $line['reference_id'],
                    'quantity' => (int) $line['quantity'],
                    'unit_price' => (string) $line['unit_price'],
                    'discount' => (string) ($line['discount'] ?: '0'),
                    'reference_buy_price' => filled($line['reference_buy_price'] ?? null) ? (string) $line['reference_buy_price'] : null,
                ];
        }

        $payments = [];

        foreach ($validated['payments'] ?? [] as $payment) {
            $amount = (string) ($payment['amount'] ?? '');

            if ($amount === '' || ! is_numeric($amount) || (float) $amount <= 0) {
                continue;
            }

            $payments[] = [
                'method' => $payment['method'],
                'amount' => $amount,
                'reference' => $payment['reference'] ?: null,
            ];
        }

        try {
            $saleData = [
                'business_unit_id' => (int) $validated['unitId'],
                'customer_id' => $this->customerId,
                'items' => $items,
                'payments' => $payments,
                'discount_total' => (string) ($validated['invoiceDiscount'] ?: '0'),
                'notes' => $this->notes ?: null,
                'idempotency_key' => $this->idempotencyKey,
            ];
            if ($this->exchangeEnabled) {
                $this->authorize('exchange.create');
                $sale = app(ExchangeService::class)->post($saleData, $this->incoming, [
                    'direction' => $this->exchangeDirection, 'payments' => $this->exchangeDirection === 'EVEN' ? [] : $this->exchangePayments,
                ], auth()->user());
            } else {
                if ($this->totals()['due']->isPositive()) {
                    $saleData['repayment_plan'] = [
                        'type' => $this->saleTerms === 'INSTALLMENT' ? 'INSTALLMENT' : 'DUE',
                        'first_date' => $this->saleTerms === 'INSTALLMENT' ? $this->firstInstallmentDate : $this->dueClearanceDate,
                        'months' => $this->saleTerms === 'INSTALLMENT' ? $this->installmentMonths : null,
                    ];
                } elseif ($this->saleTerms === 'INSTALLMENT') {
                    $this->addError('monthlyInstallment', 'Leave an unpaid balance to create an installment plan.');

                    return;
                }
                $saleData['emi_rate'] = $this->saleTerms === 'INSTALLMENT' ? $this->emiRate : '0';
                $sale = $sales->post($saleData, auth()->user());
            }
        } catch (ValidationException $exception) {
            if (! $this->exchangeEnabled) {
                $map = ['type' => 'saleTerms', 'first_date' => $this->saleTerms === 'INSTALLMENT' ? 'firstInstallmentDate' : 'dueClearanceDate', 'monthly_amount' => 'monthlyInstallment', 'months' => 'installmentMonths'];
                throw ValidationException::withMessages(collect($exception->errors())->mapWithKeys(fn ($messages, $key) => [$map[$key] ?? $key => $messages])->all());
            }
            $incomingKeys = array_keys(ExchangeService::incomingRules());
            $this->exchangeModalOpen = true;
            $mapped = [];
            foreach ($exception->errors() as $key => $messages) {
                $mapped[str_starts_with($key, 'payments') ? 'exchangePayments'.substr($key, strlen('payments')) : (in_array($key, $incomingKeys, true) ? 'incoming.'.$key : 'exchange')] = $messages;
            }
            throw ValidationException::withMessages($mapped);
        } catch (ErpException $exception) {
            if ($this->exchangeEnabled) {
                $this->exchangeModalOpen = true;
            }
            foreach ($exception->errors() as $field => $message) {
                $this->addError($field, $message);
            }

            $this->addError('sale', $exception->getMessage());

            return;
        }

        session()->flash('success', "Invoice {$sale->invoice_no} posted.");

        $this->redirect(route('invoices.show', $sale), navigate: true);
    }

    /**
     * @return array{subtotal: Money, line_discount: Money, invoice_discount: Money, total: Money, paid: Money, due: Money}
     */
    private function totals(): array
    {
        $subtotal = Money::zero();
        $lineDiscount = Money::zero();

        foreach ($this->lines as $line) {
            $price = Money::of(is_numeric($line['unit_price']) ? (string) $line['unit_price'] : '0');
            $quantity = max(1, (int) $line['quantity']);
            $discount = Money::of(is_numeric($line['discount']) ? (string) $line['discount'] : '0');

            $subtotal = $subtotal->add($price->mul($quantity)->sub($discount));
            $lineDiscount = $lineDiscount->add($discount);
        }

        $invoiceDiscount = Money::of(is_numeric($this->invoiceDiscount) ? $this->invoiceDiscount : '0');
        $total = $subtotal->sub($invoiceDiscount);

        $paid = Money::zero();

        foreach ($this->payments as $payment) {
            $amount = $payment['amount'];
            $paid = $paid->add(Money::of(is_numeric($amount) ? (string) $amount : '0'));
        }

        $emiCharge = Money::zero();
        $financed = $total->sub($paid);
        if (! $this->exchangeEnabled && $this->saleTerms === 'INSTALLMENT' && $financed->isPositive() && preg_match('/^\d+(\.\d{1,2})?$/', $this->emiRate) && (float) $this->emiRate >= 0 && (float) $this->emiRate <= 100) {
            $emiCharge = Money::of(bcdiv(bcmul($financed->amount, $this->emiRate, 8), '100', 8));
            $total = $total->add($emiCharge);
        }

        return [
            'emi_charge' => $emiCharge,
            'cash_price' => $total->sub($emiCharge),
            'subtotal' => $subtotal,
            'line_discount' => $lineDiscount,
            'invoice_discount' => $invoiceDiscount,
            'total' => $total,
            'paid' => $paid,
            'due' => $total->sub($paid),
        ];
    }

    private function sellingPriceWarnings(): array
    {
        $phones = SerializedUnit::with('activeCycle')->whereIn('id', collect($this->lines)->where('line_type', 'PHONE')->pluck('reference_id'))->get()->keyBy('id');
        $balances = AccessoryStockBalance::where('business_unit_id', $this->unitId)->whereIn('product_variant_id', collect($this->lines)->where('line_type', 'ACCESSORY')->pluck('reference_id'))->get()->keyBy('product_variant_id');
        $rows = [];
        foreach (collect($this->lines)->sortBy(fn ($line) => $line['line_type'] === 'PHONE' ? 0 : 1) as $index => $line) {
            $quantity = max(1, (int) $line['quantity']);
            $price = Money::of(is_numeric($line['unit_price']) ? (string) $line['unit_price'] : '0');
            $discount = Money::of(is_numeric($line['discount']) ? (string) $line['discount'] : '0');
            $cost = $line['line_type'] === 'PHONE'
                ? ($phones->get($line['reference_id'])?->activeCycle?->effective_cost_basis ?? '0')
                : ($balances->get($line['reference_id'])?->average_cost ?? '0');
            $rows[$index] = ['net' => $price->mul($quantity)->sub($discount), 'cost' => Money::of($cost)->mul($quantity)];
        }

        return app(SellingPriceGuard::class)->warnings($rows, Money::of(is_numeric($this->invoiceDiscount) ? $this->invoiceDiscount : '0'));
    }

    public function render(): View
    {
        $user = auth()->user();
        $unitIds = $user->accessibleUnitIds();
        $unit = BusinessUnit::query()->whereIn('id', $unitIds)->active()->find((int) $this->unitId);
        $phoneStockCount = $unit !== null
            ? SerializedUnit::query()
                ->where('current_unit_id', $unit->getKey())
                ->where('current_custody', Custody::InUnit->value)
                ->where('sellability_status', Sellability::Available->value)
                ->whereHas('activeCycle')
                ->count()
            : 0;

        $phoneResults = collect();

        if ($unit !== null && mb_strlen(trim($this->phoneSearch)) >= 1) {
            $term = '%'.trim($this->phoneSearch).'%';

            $phoneResults = SerializedUnit::query()
                ->with(['variant.product.brand'])
                ->where('current_unit_id', $unit->getKey())
                ->whereHas('activeCycle')
                ->where('current_custody', Custody::InUnit->value)
                ->where('sellability_status', Sellability::Available->value)
                ->whereNotIn('id', $this->cartPhoneIds())
                ->where(fn ($query) => $query
                    ->where('primary_imei', 'like', $term)
                    ->orWhere('secondary_imei', 'like', $term)
                    ->orWhereHas('variant.product', fn ($product) => $product->where('name', 'like', $term))
                    ->orWhereHas('variant.product.brand', fn ($brand) => $brand->where('name', 'like', $term)))
                ->limit(6)
                ->get();
        }

        $accessoryResults = collect();

        if ($unit !== null && mb_strlen(trim($this->phoneSearch ?: $this->accessorySearch)) >= 1) {
            $term = '%'.trim($this->phoneSearch ?: $this->accessorySearch).'%';

            $accessoryResults = AccessoryStockBalance::query()
                ->with(['variant.product.brand'])
                ->where('business_unit_id', $unit->getKey())
                ->when(! AccessoryStockService::negativeAllowed(), fn ($query) => $query->whereRaw('(qty_on_hand - qty_reserved) > 0'))
                ->whereNotIn('product_variant_id', $this->cartAccessoryIds())
                ->whereHas('variant', fn ($variant) => $variant
                    ->where('sku', 'like', $term)
                    ->orWhereHas('product', fn ($product) => $product->where('name', 'like', $term)
                        ->orWhereHas('brand', fn ($brand) => $brand->where('name', 'like', $term))))
                ->limit(6)
                ->get();
        }

        $this->syncExchangeSettlement();
        $totals = $this->totals();
        $repaymentPreview = [];
        if (! $this->exchangeEnabled && $totals['due']->isPositive()) {
            try {
                $repaymentPreview = app(PaymentScheduleService::class)->build($totals['due'], [
                    'type' => $this->saleTerms === 'INSTALLMENT' ? 'INSTALLMENT' : 'DUE',
                    'first_date' => $this->saleTerms === 'INSTALLMENT' ? $this->firstInstallmentDate : $this->dueClearanceDate,
                    'months' => $this->saleTerms === 'INSTALLMENT' ? $this->installmentMonths : null,
                ]);
            } catch (ValidationException $exception) {
                // Form validation is displayed when posting; incomplete inputs do not break the preview.
            }
        }
        $this->monthlyInstallment = $this->saleTerms === 'INSTALLMENT' && $repaymentPreview !== [] ? $repaymentPreview[0]['amount'] : '';
        $incomingMatch = app(SerialIdentityService::class)->findByImei($this->incoming['primaryImei'] ?? null);
        if ($incomingMatch && ! $user->can('view', $incomingMatch)) {
            $incomingMatch = null;
        }
        $exchangeDifference = $totals['total']->sub(is_numeric($this->incoming['buyingPrice'] ?? '') ? $this->incoming['buyingPrice'] : '0');

        $exchangePaid = Money::zero();
        foreach ($this->exchangeDirection === 'EVEN' ? [] : $this->exchangePayments as $payment) {
            $value = (string) ($payment['amount'] ?? '');
            if (preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
                $exchangePaid = $exchangePaid->add($value);
            }
        }
        $exchangeRequired = $exchangeDifference->isNegative() ? Money::zero()->sub($exchangeDifference) : $exchangeDifference;

        $activeExactMethod = count($this->payments) === 1 && ! $totals['due']->isPositive() && $totals['paid']->equals($totals['total']) ? ($this->payments[0]['method'] ?? null) : null;

        $searchIdentity = trim($this->phoneSearch) !== '' ? app(SerialIdentityService::class)->findByImei($this->phoneSearch) : null;
        if ($searchIdentity && (! auth()->user()->can('view', $searchIdentity) || in_array((int) $searchIdentity->id, $this->cartPhoneIds(), true))) {
            $searchIdentity = null;
        }

        $deliveryResults = collect();
        if ($unit && trim($this->phoneSearch) !== '') {
            $term = '%'.trim($this->phoneSearch).'%';
            $deliveryResults = ExternalDelivery::with(['customer', 'phone.variant.product.brand', 'sale'])
                ->where('business_unit_id', $unit->id)
                ->whereNotIn('serialized_unit_id', $this->cartPhoneIds())
                ->where(fn ($q) => $q->where('status', 'OUT')->orWhere(fn ($q) => $q->where('status', 'SOLD')->whereHas('sale', fn ($q) => $q->where('due_total', '>', 0))))
                ->where(fn ($q) => $q->whereHas('customer', fn ($q) => $q->where('name', 'like', $term)->orWhere('phone', 'like', $term))
                    ->orWhereHas('phone', fn ($q) => $q->where('primary_imei', 'like', $term)->orWhere('secondary_imei', 'like', $term)
                        ->orWhereHas('variant.product', fn ($q) => $q->where('name', 'like', $term)->orWhere('model', 'like', $term))))
                ->latest('id')->limit(12)->get()
                ->filter(fn ($delivery) => $delivery->phone && $user->can('view', $delivery->phone));
        }

        return view('livewire.pos.terminal', [
            'deliveryResults' => $deliveryResults,
            'sellingPriceWarnings' => $this->sellingPriceWarnings(),
            'labelProducts' => $this->labelProducts(),
            'actionPhone' => $this->actionPhone(),
            'searchIdentity' => $searchIdentity,
            'quickTools' => $this->quickTools(),
            'shortcuts' => PosShortcuts::current(),
            'shortcutGroups' => collect(PosShortcuts::ACTIONS)->map(fn ($action, $key) => ['key' => $key, 'label' => $action[0], 'group' => $action[1]])->groupBy('group')->all(),
            'quickToolInfo' => $this->quickTool ? ($this->quickTools()[$this->quickTool] ?? null) : null,
            'transferPhones' => SerializedUnit::with('variant.product.brand')->whereIn('id', $this->transferPhoneIds)->get(),
            'activeExactMethod' => $activeExactMethod,
            'exchangePaid' => $exchangePaid,
            'exchangeRemaining' => $exchangeRequired->sub($exchangePaid),
            'repaymentPreview' => $repaymentPreview,
            'incomingMatch' => $incomingMatch,
            'exchangeDifference' => $exchangeDifference,
            'brands' => Brand::orderBy('name')->get(),
            'exchangeModels' => Product::phones()->with('brand')->where('is_active', true)->get()->filter(fn ($p) => mb_strtolower($p->brand?->name ?? '') === mb_strtolower(trim($this->incoming['brandName'] ?? ''))),
            'exchangeCountries' => collect(['Bangladesh', 'China', 'Hong Kong', 'India', 'Japan', 'Singapore', 'United Arab Emirates', 'United Kingdom', 'United States'])->merge(ProductVariant::whereNotNull('country')->distinct()->pluck('country'))->unique()->sort(),
            'exchangeColours' => ProductVariant::whereNotNull('color')->distinct()->pluck('color'),
            'exchangeAccessories' => ProductVariant::whereHas('product', fn ($q) => $q->where('product_type', 'ACCESSORY')->where('is_active', true))->get(),
            'units' => BusinessUnit::query()->whereIn('id', $unitIds)->active()->ordered()->get(),
            'unit' => $unit,
            'phoneStockCount' => $phoneStockCount,
            'customers' => Customer::query()->active()->orderBy('name')->limit(300)->get(),
            'selectedCustomer' => $this->customerId !== null ? Customer::query()->find($this->customerId) : null,
            'phoneResults' => $phoneResults,
            'accessoryResults' => $accessoryResults,
            'paymentMethods' => PaymentMethod::cases(),
            'totals' => $totals,
            'currency' => config('erp.currency.symbol'),
            'recentSales' => Sale::query()
                ->with(['customer', 'items', 'payments', 'exchange'])
                ->where('business_unit_id', $unit?->id ?? 0)
                ->whereBetween('posted_at', [BusinessClock::businessDayStartUtc(), BusinessClock::businessDayEndUtc()])
                ->latest('posted_at')
                ->limit(10)
                ->get(),
        ]);
    }
}
