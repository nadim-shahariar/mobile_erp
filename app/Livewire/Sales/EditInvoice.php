<?php

declare(strict_types=1);

namespace App\Livewire\Sales;

use App\Domain\Sales\SaleCorrectionService;
use App\Exceptions\ErpException;
use App\Models\Customer;
use App\Models\Sale;
use App\Support\Money;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

#[Layout('layouts.app')]
class EditInvoice extends Component
{
    #[Locked]
    public int $saleId;

    /** @var array<string, array{description: string, quantity: int, unit_price: string, discount: string}> */
    public array $lines = [];

    public string $invoiceDiscount = '0';

    public ?int $customerId = null;

    public string $notes = '';

    public function mount(Sale $sale): void
    {
        $this->authorize('update', $sale);
        $sale->load('items', 'customer');

        $this->saleId = $sale->getKey();
        $this->invoiceDiscount = (string) $sale->invoice_discount_total;
        $this->customerId = $sale->customer_id;
        $this->notes = (string) $sale->notes;

        foreach ($sale->items as $item) {
            $this->lines[(string) $item->id] = [
                'description' => $item->description,
                'quantity' => (int) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'discount' => (string) $item->discount,
                'reference_buy_price' => (string) ($item->reference_buy_price ?? ''),
            ];
        }
    }

    public function save(SaleCorrectionService $correction): void
    {
        $sale = Sale::query()->findOrFail($this->saleId);
        $this->authorize('update', $sale);

        $this->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'lines.*.discount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'lines.*.reference_buy_price' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'invoiceDiscount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:999999999'],
            'customerId' => ['nullable', 'integer', 'exists:customers,id'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $correction->update($sale, [
                'lines' => $this->lines,
                'invoice_discount' => $this->invoiceDiscount,
                'customer_id' => $this->customerId,
                'notes' => $this->notes,
            ], auth()->user());
        } catch (ErpException $exception) {
            $this->addError('sale', $exception->getMessage());

            return;
        }

        session()->flash('success', 'Invoice corrected. The original invoice number was kept and the change was audited.');
        $this->redirect(route('invoices.show', $this->saleId), navigate: true);
    }

    public function render()
    {
        $sale = Sale::query()->with('customer', 'businessUnit')->findOrFail($this->saleId);
        $this->authorize('view', $sale);

        $subtotal = Money::zero();
        $lineDiscount = Money::zero();

        foreach ($this->lines as $line) {
            $base = Money::of($line['unit_price'])->mul((int) $line['quantity']);
            $subtotal = $subtotal->add($base);
            $lineDiscount = $lineDiscount->add($line['discount']);
        }

        $invoiceDiscount = Money::of($this->invoiceDiscount);
        $total = $subtotal->sub($lineDiscount)->sub($invoiceDiscount);
        $paid = Money::of((string) $sale->paid_total);

        return view('livewire.sales.edit-invoice', [
            'sale' => $sale,
            'customers' => Customer::query()->active()->orderBy('name')->limit(500)->get(),
            'subtotal' => $subtotal,
            'lineDiscount' => $lineDiscount,
            'invoiceDiscountMoney' => $invoiceDiscount,
            'total' => $total,
            'paid' => $paid,
            'due' => $total->sub($paid),
            'currency' => config('erp.currency.symbol'),
        ]);
    }
}
