<div class="space-y-4">
    <x-erp.page-header :title="'Correct invoice '.$sale->invoice_no" subtitle="Fix a posted invoice's prices, discounts, customer or note. Stock, item identity and tenders stay unchanged.">
        <x-slot:actions>
            <a href="{{ route('invoices.show', $sale) }}" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700">Cancel</a>
        </x-slot:actions>
    </x-erp.page-header>

    @error('sale')<div class="rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{{ $message }}</div>@enderror

    <form wire:submit="save" class="space-y-4">
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900">
            <p class="font-semibold">What can be corrected here</p>
            <p class="mt-1">Line prices, line discounts, reference buying price, invoice discount, customer and invoice note. Phones/accessories, quantities, payments and installment schedules are not changed. The invoice keeps its number and an audit trail of the old and new values.</p>
            <p class="mt-1">The reference buying price is display-only; it never changes the real inventory cost, supplier purchase, payable or accounting.</p>
        </div>

        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
            <table class="w-full min-w-[760px] text-left text-sm">
                <thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Item</th><th class="p-3 text-right">Qty</th><th class="p-3 text-right">Unit price</th><th class="p-3 text-right">Line discount</th><th class="p-3 text-right">Reference buy</th><th class="p-3 text-right">Line total</th></tr></thead>
                <tbody>
                    @foreach ($lines as $id => $line)
                        <tr class="border-t border-slate-100">
                            <td class="p-3"><p class="font-medium text-slate-900">{{ $line['description'] }}</p><p class="text-xs text-slate-500">Item #{{ $id }}</p></td>
                            <td class="p-3 text-right">{{ $line['quantity'] }}</td>
                            <td class="p-3"><input type="text" inputmode="decimal" wire:model.live="lines.{{ $id }}.unit_price" class="w-28 rounded-lg border-slate-300 text-right text-sm">@error("lines.{$id}.unit_price")<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</td>
                            <td class="p-3"><input type="text" inputmode="decimal" wire:model.live="lines.{{ $id }}.discount" class="w-28 rounded-lg border-slate-300 text-right text-sm">@error("lines.{$id}.discount")<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</td>
                            <td class="p-3"><input type="text" inputmode="decimal" wire:model.live="lines.{{ $id }}.reference_buy_price" placeholder="display only" class="w-28 rounded-lg border-slate-300 text-right text-sm">@error("lines.{$id}.reference_buy_price")<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</td>
                            <td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($line['unit_price'])->mul((int) $line['quantity'])->sub($line['discount'])->formatted() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="grid gap-4 rounded-xl border border-slate-200 bg-white p-4 shadow-sm md:grid-cols-2">
            <div class="space-y-3">
                <label class="block text-xs font-semibold text-slate-600">Customer
                    <select wire:model="customerId" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                        <option value="">Walk-in customer</option>
                        @foreach ($customers as $customer)<option value="{{ $customer->id }}">{{ $customer->displayName() }}@if($customer->phone) · {{ $customer->phone }}@endif</option>@endforeach
                    </select>
                    @error('customerId')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </label>
                <label class="block text-xs font-semibold text-slate-600">Invoice discount
                    <input type="text" inputmode="decimal" wire:model.live="invoiceDiscount" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                    @error('invoiceDiscount')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </label>
                <label class="block text-xs font-semibold text-slate-600">Invoice note
                    <textarea wire:model="notes" rows="3" maxlength="1000" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></textarea>
                    @error('notes')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                </label>
            </div>
            <div class="rounded-lg bg-slate-50 p-4 text-sm">
                <p class="flex justify-between border-b border-slate-200 py-1"><span>Subtotal</span><span>{{ $currency }}{{ $subtotal->formatted() }}</span></p>
                <p class="flex justify-between border-b border-slate-200 py-1"><span>Line discounts</span><span>{{ $currency }}{{ $lineDiscount->formatted() }}</span></p>
                <p class="flex justify-between border-b border-slate-200 py-1"><span>Invoice discount</span><span>{{ $currency }}{{ $invoiceDiscountMoney->formatted() }}</span></p>
                <p class="flex justify-between border-b border-slate-200 py-2 text-base font-bold"><span>Corrected total</span><span>{{ $currency }}{{ $total->formatted() }}</span></p>
                <p class="flex justify-between py-1"><span>Already paid</span><span>{{ $currency }}{{ $paid->formatted() }}</span></p>
                <p class="flex justify-between py-1 font-semibold {{ $due->isNegative() ? 'text-rose-700' : 'text-slate-700' }}"><span>Balance / due</span><span>{{ $currency }}{{ $due->formatted() }}</span></p>
                @if ($due->isNegative())<p class="mt-2 rounded bg-rose-100 p-2 text-xs text-rose-800">The corrected total is below the paid amount. Refund or adjust the payment first.</p>@endif
                <p class="mt-3 text-xs text-slate-500">Paid amount and payment history stay unchanged.</p>
            </div>
        </div>

        <div class="flex flex-wrap justify-end gap-2">
            <a href="{{ route('invoices.show', $sale) }}" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancel</a>
            <button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Save correction</button>
        </div>
    </form>
</div>
