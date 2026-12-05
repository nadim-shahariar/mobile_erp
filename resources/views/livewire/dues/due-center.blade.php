<div>
    <x-erp.page-header title="Due collection & payment" subtitle="Collect what customers owe and pay what you owe suppliers in {{ $unit->name }}. Every entry posts to cash/bank and the ledger.">
        <x-slot:actions>
            @if ($canCollect)<a href="{{ route('customers.index') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">Customers</a>@endif
            @if ($canPay)<a href="{{ route('suppliers.index') }}" class="rounded-lg border border-slate-300 bg-white px-3 py-2 text-sm font-semibold text-slate-700">Suppliers</a>@endif
        </x-slot:actions>
    </x-erp.page-header>

    @if (session('success'))<p role="status" class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800">{{ session('success') }}</p>@endif
    @if (session('error'))<p role="alert" class="mb-4 rounded-lg border border-rose-200 bg-rose-50 px-4 py-3 text-sm text-rose-800">{{ session('error') }}</p>@endif

    <div class="mb-5 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        @if ($canCollect)
            <x-erp.stat label="Customers owe you" :value="$currency.number_format((float) $receivable->amount, 2)" icon="users" featured hint="Receivable in this branch" />
            <x-erp.stat label="Collected today" :value="$currency.number_format((float) $collectedToday->amount, 2)" icon="wallet" />
        @endif
        @if ($canPay)
            <x-erp.stat label="You owe suppliers" :value="$currency.number_format((float) $payable->amount, 2)" icon="truck" hint="Payable in this branch" />
            <x-erp.stat label="Paid to suppliers today" :value="$currency.number_format((float) $paidToday->amount, 2)" icon="receipt" />
        @endif
    </div>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <div class="flex flex-wrap gap-1 rounded-xl border border-slate-200 bg-white p-1" role="tablist">
            @if ($canCollect)<button type="button" role="tab" aria-selected="{{ $tab === 'customers' ? 'true' : 'false' }}" wire:click="setTab('customers')" class="rounded-lg px-4 py-2 text-sm font-semibold {{ $tab === 'customers' ? 'bg-emerald-600 text-white' : 'text-slate-600 hover:bg-slate-50' }}">Customer due · collect</button>@endif
            @if ($canPay)<button type="button" role="tab" aria-selected="{{ $tab === 'suppliers' ? 'true' : 'false' }}" wire:click="setTab('suppliers')" class="rounded-lg px-4 py-2 text-sm font-semibold {{ $tab === 'suppliers' ? 'bg-indigo-600 text-white' : 'text-slate-600 hover:bg-slate-50' }}">Supplier due · pay</button>@endif
            @if ($canCollect)<button type="button" role="tab" aria-selected="{{ $tab === 'collections' ? 'true' : 'false' }}" wire:click="setTab('collections')" class="rounded-lg px-4 py-2 text-sm font-semibold {{ $tab === 'collections' ? 'bg-slate-800 text-white' : 'text-slate-600 hover:bg-slate-50' }}">Collection history</button>@endif
            @if ($canPay)<button type="button" role="tab" aria-selected="{{ $tab === 'payments' ? 'true' : 'false' }}" wire:click="setTab('payments')" class="rounded-lg px-4 py-2 text-sm font-semibold {{ $tab === 'payments' ? 'bg-slate-800 text-white' : 'text-slate-600 hover:bg-slate-50' }}">Supplier payment history</button>@endif
        </div>
        <label class="w-full sm:w-72"><span class="sr-only">Search</span><input type="search" wire:model.live.debounce.300ms="search" placeholder="{{ match ($tab) { 'customers' => 'Search customer name or phone', 'suppliers' => 'Search supplier name or phone', 'collections' => 'Customer, phone, receipt or TrxID', default => 'Supplier, phone, bill no or reference' } }}" class="w-full rounded-lg border-slate-300 text-sm"></label>
    </div>

    @if ($history)
        <div class="mb-4 flex flex-wrap items-end gap-3 rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
            <label class="text-xs font-semibold text-slate-600">From<input type="date" wire:model.live="from" class="mt-1 block rounded-lg border-slate-300 text-sm"></label>
            <label class="text-xs font-semibold text-slate-600">To<input type="date" wire:model.live="to" class="mt-1 block rounded-lg border-slate-300 text-sm"></label>
            <label class="text-xs font-semibold text-slate-600">Method
                <select wire:model.live="methodFilter" class="mt-1 block rounded-lg border-slate-300 text-sm"><option value="">All methods</option>@foreach ($paymentMethods as $paymentMethod)<option value="{{ $paymentMethod->value }}">{{ $paymentMethod->label() }}</option>@endforeach</select>
            </label>
            <button type="button" wire:click="clearFilters" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-50">Clear</button>
            <div class="ml-auto text-right">
                <p class="text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ $history['count'] }} {{ $tab === 'collections' ? 'collections' : 'payments' }}</p>
                <p class="text-xl font-bold tabular-nums {{ $tab === 'collections' ? 'text-emerald-700' : 'text-indigo-700' }}">{{ $currency }}{{ number_format((float) $history['total']->amount, 2) }}</p>
            </div>
        </div>
        <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
            <table class="w-full text-left text-sm">
                @if ($tab === 'collections')
                    <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Date</th><th class="px-4 py-3">Receipt</th><th class="px-4 py-3">Customer</th><th class="px-4 py-3">Invoices paid</th><th class="px-4 py-3">Received in</th><th class="px-4 py-3">Reference / note</th><th class="px-4 py-3">By</th><th class="px-4 py-3 text-right">Amount</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($history['rows'] as $payment)
                            <tr wire:key="col-{{ $payment->id }}">
                                <td class="whitespace-nowrap px-4 py-3 text-xs text-slate-600">{{ $payment->received_at?->timezone(config('erp.timezone'))->format('d M Y, h:i A') }}</td>
                                <td class="whitespace-nowrap px-4 py-3 font-mono text-xs">{{ $payment->receipt_no }}</td>
                                <td class="px-4 py-3"><p class="font-medium text-slate-900">{{ $payment->customer?->displayName() ?? '—' }}</p><p class="text-xs text-slate-500">{{ $payment->customer?->phone }}</p></td>
                                <td class="px-4 py-3 text-xs">@foreach ($payment->allocations as $allocation)@if ($allocation->sale)<a href="{{ route('invoices.show', $allocation->sale) }}" class="text-indigo-700 underline">{{ $allocation->sale->invoice_no }}</a> <span class="text-slate-500">({{ number_format((float) $allocation->amount, 2) }})</span>@if (! $loop->last), @endif @endif @endforeach</td>
                                <td class="px-4 py-3 text-xs">{{ $payment->account?->name ?? '—' }}</td>
                                <td class="px-4 py-3 text-xs text-slate-600">{{ collect([$payment->reference, $payment->notes])->filter()->implode(' · ') ?: '—' }}</td>
                                <td class="px-4 py-3 text-xs text-slate-600">{{ $payment->receiver?->name ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-emerald-700">{{ $currency }}{{ number_format((float) $payment->amount, 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-10 text-center text-sm text-slate-500">No collections match these filters.</td></tr>
                        @endforelse
                    </tbody>
                @else
                    <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Date</th><th class="px-4 py-3">Type</th><th class="px-4 py-3">Supplier</th><th class="px-4 py-3">Bills paid</th><th class="px-4 py-3">Paid by</th><th class="px-4 py-3">Reference</th><th class="px-4 py-3">By</th><th class="px-4 py-3 text-right">Amount</th></tr></thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($history['rows'] as $row)
                            <tr wire:key="pay-{{ $row['key'] }}">
                                <td class="whitespace-nowrap px-4 py-3 text-xs text-slate-600">{{ $row['at']?->timezone(config('erp.timezone'))->format('d M Y, h:i A') }}</td>
                                <td class="px-4 py-3"><span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $row['kind'] === 'Due payment' ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-700' }}">{{ $row['kind'] }}</span></td>
                                <td class="px-4 py-3 font-medium text-slate-900">{{ $row['party'] }}</td>
                                <td class="px-4 py-3 text-xs text-slate-600">{{ $row['bills'] ?: '—' }}</td>
                                <td class="px-4 py-3 text-xs">{{ $row['method'] }}</td>
                                <td class="px-4 py-3 text-xs text-slate-600">{{ $row['reference'] ?: '—' }}</td>
                                <td class="px-4 py-3 text-xs text-slate-600">{{ $row['by'] ?? '—' }}</td>
                                <td class="whitespace-nowrap px-4 py-3 text-right font-semibold tabular-nums text-indigo-700">{{ $currency }}{{ number_format((float) $row['amount'], 2) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="8" class="px-4 py-10 text-center text-sm text-slate-500">No supplier payments match these filters.</td></tr>
                        @endforelse
                    </tbody>
                @endif
            </table>
        </div>
        <div class="mt-4">{{ $history['rows']->links() }}</div>
    @else
    <div class="grid gap-5 xl:grid-cols-3">
        <div class="xl:col-span-2">
            <div class="overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
                <table class="w-full text-left text-sm">
                    @if ($tab === 'customers')
                        <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Customer</th><th class="px-4 py-3">Invoices due</th><th class="px-4 py-3">Oldest</th><th class="px-4 py-3 text-right">Due</th><th class="px-4 py-3"></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($customerRows as $row)
                                <tr wire:key="due-customer-{{ $row->customer_id }}">
                                    <td class="px-4 py-3"><p class="font-semibold text-slate-900">{{ $row->customer?->displayName() ?? 'Customer #'.$row->customer_id }}</p><p class="text-xs text-slate-500">{{ $row->customer?->phone ?: '—' }}</p></td>
                                    <td class="px-4 py-3">{{ $row->invoices }}</td>
                                    <td class="px-4 py-3 text-xs text-slate-500">{{ $row->oldest ? \Illuminate\Support\Carbon::parse($row->oldest)->timezone(config('erp.timezone'))->format('d M Y') : '—' }}</td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums text-amber-700">{{ $currency }}{{ number_format((float) $row->due, 2) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right"><button type="button" wire:click="showHistory('customer', @js($row->customer?->name ?? ''))" class="mr-2 text-xs font-semibold text-slate-500 underline hover:text-slate-800">History</button><button type="button" wire:click="openCustomer({{ $row->customer_id }})" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700">Collect</button></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">No customer dues in this branch.</td></tr>
                            @endforelse
                        </tbody>
                    @else
                        <thead class="bg-slate-50 text-xs font-semibold text-slate-600"><tr><th class="px-4 py-3">Supplier</th><th class="px-4 py-3">Unpaid bills</th><th class="px-4 py-3">Oldest</th><th class="px-4 py-3 text-right">Due</th><th class="px-4 py-3"></th></tr></thead>
                        <tbody class="divide-y divide-slate-100">
                            @forelse ($supplierRows as $row)
                                <tr wire:key="due-supplier-{{ $row->supplier_id }}">
                                    <td class="px-4 py-3"><p class="font-semibold text-slate-900">{{ $row->supplier?->name ?? 'Supplier #'.$row->supplier_id }}</p><p class="text-xs text-slate-500">{{ $row->supplier?->phone ?: '—' }}</p></td>
                                    <td class="px-4 py-3">{{ $row->bills }}</td>
                                    <td class="px-4 py-3 text-xs text-slate-500">{{ $row->oldest ? \Illuminate\Support\Carbon::parse($row->oldest)->format('d M Y') : '—' }}</td>
                                    <td class="px-4 py-3 text-right font-semibold tabular-nums text-amber-700">{{ $currency }}{{ number_format((float) $row->due, 2) }}</td>
                                    <td class="whitespace-nowrap px-4 py-3 text-right"><button type="button" wire:click="showHistory('supplier', @js($row->supplier?->name ?? ''))" class="mr-2 text-xs font-semibold text-slate-500 underline hover:text-slate-800">History</button><button type="button" wire:click="openSupplier({{ $row->supplier_id }})" class="rounded-lg bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-700">Pay</button></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="px-4 py-10 text-center text-sm text-slate-500">Nothing is due to suppliers in this branch.</td></tr>
                            @endforelse
                        </tbody>
                    @endif
                </table>
            </div>
        </div>

        <aside class="space-y-4">
            @if ($canCollect)
                <x-erp.card title="Recent collections">
                    <x-slot:actions><button type="button" wire:click="setTab('collections')" class="text-xs font-semibold text-indigo-700 underline">See all</button></x-slot:actions>
                    <ul class="divide-y divide-slate-100 text-sm">
                        @forelse ($recentCollections as $payment)
                            <li class="flex justify-between gap-2 py-2"><span class="min-w-0"><span class="block truncate font-medium text-slate-800">{{ $payment->customer?->displayName() ?? '—' }}</span><span class="text-xs text-slate-500">{{ $payment->receipt_no }} · {{ $payment->received_at?->timezone(config('erp.timezone'))->format('d M, h:i A') }}</span></span><span class="shrink-0 font-semibold tabular-nums text-emerald-700">{{ $currency }}{{ number_format((float) $payment->amount, 2) }}</span></li>
                        @empty
                            <li class="py-2 text-xs text-slate-500">No collections yet.</li>
                        @endforelse
                    </ul>
                </x-erp.card>
            @endif
            @if ($canPay)
                <x-erp.card title="Recent supplier payments">
                    <x-slot:actions><button type="button" wire:click="setTab('payments')" class="text-xs font-semibold text-indigo-700 underline">See all</button></x-slot:actions>
                    <ul class="divide-y divide-slate-100 text-sm">
                        @forelse ($recentPayments as $payment)
                            <li class="flex justify-between gap-2 py-2"><span class="min-w-0"><span class="block truncate font-medium text-slate-800">{{ $payment->supplier?->name ?? '—' }}</span><span class="text-xs text-slate-500">{{ \App\Enums\PaymentMethod::tryFrom((string) $payment->payment_method)?->label() }} · {{ $payment->created_at?->timezone(config('erp.timezone'))->format('d M, h:i A') }}</span></span><span class="shrink-0 font-semibold tabular-nums text-indigo-700">{{ $currency }}{{ number_format((float) $payment->amount, 2) }}</span></li>
                        @empty
                            <li class="py-2 text-xs text-slate-500">No supplier payments yet.</li>
                        @endforelse
                    </ul>
                </x-erp.card>
            @endif
        </aside>
    </div>

    @endif

    @if ($partyType && $dialogParty)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/60 p-3 sm:items-center" role="dialog" aria-modal="true" aria-labelledby="due-dialog-title" x-data x-on:keydown.escape.window="$wire.closeDialog()" wire:key="due-dialog-{{ $paymentKey }}">
            <form wire:submit="savePayment" class="w-full max-w-lg rounded-2xl bg-white shadow-2xl">
                <header class="border-b border-slate-200 px-5 py-4">
                    <h2 id="due-dialog-title" class="text-lg font-semibold text-slate-900">{{ $partyType === 'customer' ? 'Collect due from' : 'Pay supplier' }} · {{ $partyType === 'customer' ? $dialogParty->displayName() : $dialogParty->name }}</h2>
                    <p class="mt-1 text-sm text-slate-500">Total due in {{ $unit->name }}: <strong class="text-amber-700">{{ $currency }}{{ number_format((float) $dialogDue->amount, 2) }}</strong></p>
                </header>
                <div class="space-y-4 px-5 py-4">
                    @if ($partyType === 'customer')
                        <label class="block text-xs font-semibold text-slate-600">Apply to
                            <select wire:model.live="saleId" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                                <option value="">All due invoices (oldest first)</option>
                                @foreach ($dialogInvoices as $invoice)<option value="{{ $invoice->id }}">{{ $invoice->invoice_no }} · {{ $invoice->posted_at?->timezone(config('erp.timezone'))->format('d M Y') }} · due {{ $currency }}{{ number_format((float) $invoice->due_total, 2) }}</option>@endforeach
                            </select>
                        </label>
                    @else
                        <div class="rounded-lg bg-slate-50 p-3 text-xs text-slate-600">
                            <p class="mb-1 font-semibold text-slate-700">Unpaid bills (settled oldest first)</p>
                            <ul class="space-y-0.5">@foreach ($dialogBills->take(6) as $bill)<li class="flex justify-between"><span>{{ $bill->document_no }} · {{ $bill->purchase_date?->format('d M Y') }}</span><span class="tabular-nums">{{ $currency }}{{ number_format((float) $bill->due_amount, 2) }}</span></li>@endforeach</ul>
                            @if ($dialogBills->count() > 6)<p class="mt-1">+ {{ $dialogBills->count() - 6 }} more</p>@endif
                        </div>
                    @endif
                    <div>
                        <div class="flex items-end justify-between gap-2"><label for="due-amount" class="text-xs font-semibold text-slate-600">Amount ({{ $currency }})</label><button type="button" wire:click="fillFullDue" class="text-xs font-semibold text-indigo-700 underline">Full due</button></div>
                        <input id="due-amount" type="text" inputmode="decimal" wire:model="amount" autofocus class="mt-1 w-full rounded-lg border-slate-300 text-right text-lg font-semibold">
                        @error('amount')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="text-xs font-semibold text-slate-600">{{ $partyType === 'customer' ? 'Received by' : 'Paid by' }}
                            <select wire:model="method" class="mt-1 w-full rounded-lg border-slate-300 text-sm">@foreach ($paymentMethods as $paymentMethod)<option value="{{ $paymentMethod->value }}">{{ $paymentMethod->label() }}</option>@endforeach</select>
                            @error('method')<span class="mt-1 block text-xs text-rose-600">{{ $message }}</span>@enderror
                        </label>
                        <label class="text-xs font-semibold text-slate-600">Reference (optional)
                            <input type="text" wire:model="reference" placeholder="TrxID / cheque no." class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                        </label>
                    </div>
                    @if ($partyType === 'customer')
                        <label class="block text-xs font-semibold text-slate-600">Note (optional)<input type="text" wire:model="notes" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></label>
                    @endif
                </div>
                <footer class="flex flex-col-reverse gap-2 border-t border-slate-200 px-5 py-4 sm:flex-row sm:justify-end">
                    <button type="button" wire:click="closeDialog" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancel</button>
                    <button type="submit" wire:loading.attr="disabled" class="rounded-lg {{ $partyType === 'customer' ? 'bg-emerald-600' : 'bg-indigo-600' }} px-4 py-2 text-sm font-semibold text-white disabled:opacity-50">{{ $partyType === 'customer' ? 'Save collection' : 'Save payment' }}</button>
                </footer>
            </form>
        </div>
    @endif
</div>
