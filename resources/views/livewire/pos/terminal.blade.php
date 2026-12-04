<div class="pos-workspace grid gap-5 xl:grid-cols-[minmax(0,1fr)_390px]" x-data="posShortcuts(@js($shortcuts))" @keydown.window="handle($event)">
    <div class="pos-heading xl:col-span-2"><div><p class="pos-eyebrow">SALES WORKSPACE</p><h1>Point of sale</h1><p>Scan a product. Sell, send, repair or receive it here.</p></div><div class="flex flex-wrap items-center gap-2"><span class="pos-unit-badge"><span aria-hidden="true"></span>{{ $unit?->name ?? 'Select unit' }} · Counter open</span><span class="pos-stock-badge"><strong>{{ number_format($phoneStockCount) }}</strong> phones in stock</span><button type="button" @click="run('help')" class="pos-help-button" title="Keyboard shortcuts"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6" class="h-4 w-4"><rect x="2" y="5" width="16" height="10" rx="2"/><path d="M5 8h1M8 8h1M11 8h1M14 8h1M6 12h8"/></svg>Shortcuts<x-pos-kbd :combo="$shortcuts['help']" /></button></div></div>
    @include('livewire.pos.sticker-dialog')
    @if($quickToolInfo)
    <div class="fixed inset-0 z-50 flex flex-col bg-slate-900/60 p-2 sm:p-5" role="dialog" aria-modal="true" aria-label="{{ $quickToolInfo[0] }}" x-data @keydown.escape.window="$wire.closeQuickTool()" @message.window="if($event.origin===window.location.origin && $event.source===$refs.quickFrame.contentWindow && $event.data?.type==='gi-close-quick') $wire.closeQuickTool()">
        <section class="mx-auto flex min-h-0 w-full max-w-7xl flex-1 flex-col overflow-hidden rounded-xl bg-white shadow-xl">
            <header class="flex shrink-0 flex-wrap items-center justify-between gap-3 border-b bg-slate-50 p-3"><div><h2 class="font-semibold">{{ $quickToolInfo[0] }}</h2><p class="text-xs text-slate-500">Quick view · your sale stays open</p></div><button type="button" wire:click="closeQuickTool" class="rounded-lg bg-slate-900 px-4 py-2 text-sm font-semibold text-white">Done · back to POS ✕</button></header>
            <iframe loading="eager" x-ref="quickFrame" wire:key="quick-tool-{{ $quickTool }}" src="{{ route($quickToolInfo[1],['quick'=>1]) }}" title="{{ $quickToolInfo[0] }}" class="min-h-0 w-full flex-1 border-0 bg-white"></iframe>
        </section>
    </div>
    @endif

    @if($unitTransferOpen)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 p-4"><form wire:submit="transferSelectedPhone" class="max-h-[90dvh] w-full max-w-lg space-y-4 overflow-y-auto rounded-xl bg-white p-5 shadow-xl"><h2 class="font-semibold">Transfer selected phones ({{ count($transferPhoneIds) }})</h2><div class="max-h-48 overflow-y-auto text-sm">@foreach($transferPhones as $transferPhone)<p>{{ $transferPhone->displayName() }} · {{ $transferPhone->primaryIdentifier() }}</p>@endforeach</div><label class="block text-sm">Destination unit<select wire:model="transferDestination" class="mt-1 w-full rounded border-slate-300"><option value="">Select unit</option>@foreach($units->where('id','!=',(int)$unitId) as $destinationUnit)<option value="{{ $destinationUnit->id }}">{{ $destinationUnit->name }}</option>@endforeach</select></label><label class="block text-sm">Note (optional)<textarea wire:model="transferNotes" maxlength="2000" class="mt-1 w-full rounded border-slate-300"></textarea></label>@error('transferNotes')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror<p class="text-xs text-slate-500">Moves all selected phones into the destination unit and removes them from this sale. A transfer memo will be available to print.</p>@error('unitTransfer')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror @error('transferDestination')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror<div class="flex gap-2"><button type="button" wire:click="$set('unitTransferOpen',false)" class="rounded border px-3 py-2">Close</button><button wire:loading.attr="disabled" class="rounded bg-indigo-600 px-3 py-2 text-white">Transfer now</button></div></form></div>
    @endif

    <div class="min-w-0 space-y-3">
        @if(session('stockRefresh'))<p role="status" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{{ session('stockRefresh') }}</p>@endif
        <section class="pos-dock" aria-label="POS quick actions">
            <div class="pos-dock-grid">
                @can('inventory.create')
                    <button type="button" data-pos-action="new_phone" wire:click="openStockEntry('phone')" class="pos-dock-action is-green"><span class="pos-dock-icon"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="6" y="2.5" width="8" height="15" rx="2"/><path d="M9 15h2"/></svg></span><span class="pos-dock-text">+ New phone</span><x-pos-kbd :combo="$shortcuts['new_phone']" /></button>
                    <button type="button" data-pos-action="new_accessory" wire:click="openStockEntry('product')" class="pos-dock-action is-green"><span class="pos-dock-icon"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M7 3v4M13 3v4M5 7h10v3a5 5 0 0 1-10 0V7ZM10 15v2.5"/></svg></span><span class="pos-dock-text">+ New accessory</span><x-pos-kbd :combo="$shortcuts['new_accessory']" /></button>
                @endcan
                @can('exchange.create')
                    <button type="button" data-pos-action="exchange" wire:click="openExchange" class="pos-dock-action is-indigo"><span class="pos-dock-icon"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M4 7h11l-3-3M16 13H5l3 3"/></svg></span><span class="pos-dock-text">Exchange product</span><x-pos-kbd :combo="$shortcuts['exchange']" /></button>
                @endcan
                @can('customer.edit')
                    <button type="button" data-pos-action="add_customer" wire:click="openCustomerModal" class="pos-dock-action is-sky"><span class="pos-dock-icon"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="8" cy="7" r="3"/><path d="M2.5 17a5.5 5.5 0 0 1 11 0M15.5 6v5M13 8.5h5"/></svg></span><span class="pos-dock-text">New customer</span><x-pos-kbd :combo="$shortcuts['add_customer']" /></button>
                @endcan
                @can('expense.create')
                    <button type="button" data-pos-action="expense" wire:click="$dispatch('open-pos-expense')" class="pos-dock-action is-amber"><span class="pos-dock-icon"><svg aria-hidden="true" viewBox="0 0 20 20" fill="none" stroke="currentColor" stroke-width="1.6"><rect x="2.5" y="5" width="15" height="11" rx="2"/><path d="M2.5 8.5h15M13 12.5h2"/></svg></span><span class="pos-dock-text">+ Expense / salary</span><x-pos-kbd :combo="$shortcuts['expense']" /></button>
                @endcan
            </div>
            <div class="flex flex-wrap gap-2">
        <details data-pos-action="tools" class="pos-tools min-w-0 flex-1"><summary class="flex cursor-pointer items-center justify-between gap-2 rounded-lg px-3 py-2 text-sm font-semibold"><span>Counter tools · stock, receive & payments</span><x-pos-kbd :combo="$shortcuts['tools']" /></summary><p class="mt-2 text-xs text-slate-500">Reports, catalog and shop settings are in Home’s sidebar.</p><div class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">@foreach($quickTools as $toolKey=>$toolInfo)<button type="button" wire:click="openQuickTool('{{ $toolKey }}')" class="pos-tool-link">{{ $toolInfo[0] }}</button>@endforeach</div></details>
        </div></section>

        @if($unit)<livewire:pos.repair-desk :unit-id="$unitId" :key="'repair-desk-'.$unitId" />@endif

    @if($lastUnitTransferId)<div class="mb-3 rounded-lg bg-green-50 p-3 text-sm text-green-800">Unit transfer completed. <a href="{{ route('transfers.memo',$lastUnitTransferId) }}" target="_blank" rel="noopener" class="font-semibold underline">Print transfer cash memo</a></div>@endif

        @can('invoice.view')
            <details class="rounded-lg border bg-white p-3"><summary class="cursor-pointer text-sm font-semibold">Payment reminders</summary><livewire:payment-reminders :unit-id="$unitId" :key="'pos-reminders-'.$unitId" /></details>
        @endcan
        @canany(['stock.transfer.create', 'pos.sell', 'payment.collect'])<livewire:pos.stock-handoff :embedded="true" :unit-id="$unitId" :key="'stock-handoff-'.$unitId" />@endcanany
        @can('expense.create')
            <livewire:pos.expense-entry :compact="true" :unit-id="$unitId" :key="'pos-expense-'.$unitId" />
        @endcan
        <div class="pos-customer-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="flex flex-wrap items-end gap-3">
                <div class="min-w-[160px]">
                    <label for="pos-unit" class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Unit</label>
                    <select id="pos-unit" wire:model.live="unitId" class="mt-1 w-full rounded-lg border-slate-300 py-1.5 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($units as $unitOption)
                            <option value="{{ $unitOption->id }}">{{ $unitOption->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="min-w-0 w-full sm:w-auto sm:flex-1">
                    <label for="pos-customer" class="flex items-center gap-2 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Customer <x-pos-kbd :combo="$shortcuts['customer']" /></label>
                    <div class="mt-1 flex items-center gap-2">
                    <select id="pos-customer" data-pos-action="customer" wire:change="selectCustomer($event.target.value)" class="min-w-0 flex-1 rounded-lg border-slate-300 py-1.5 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        <option value="">Walk-in customer</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}" @selected($customerId === $customer->id)>{{ $customer->displayName() }}@if ($customer->phone) · {{ $customer->phone }}@endif</option>
                        @endforeach
                    </select>
                    @can('customer.edit')
                        <button type="button" wire:click="openCustomerModal" aria-label="Add new customer" title="Add new customer" class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-indigo-600 text-xl font-semibold text-white hover:bg-indigo-700">+</button>
                    @endcan
                    </div>
                    @error('customerId') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                @if ($selectedCustomer)
                    <span class="rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700">
                        Due {{ $currency }}{{ number_format((float) $selectedCustomer->outstandingBalance()->amount, 2) }}
                        @if ($selectedCustomer->credit_limit > 0)
                            · limit {{ $currency }}{{ number_format((float) $selectedCustomer->credit_limit, 2) }}
                        @endif
                    </span>
                @endif
            </div>
        </div>

        @if ($exchangeEnabled)
            <div class="rounded-xl border border-indigo-200 bg-indigo-50 p-4 text-sm">
                <div class="flex flex-wrap items-start justify-between gap-2"><div><p class="font-semibold text-indigo-900">Incoming exchange product</p><p>{{ $incoming['kind'] === 'PHONE' ? $incoming['brandName'].' '.$incoming['modelName'].' · '.$incoming['primaryImei'] : $incoming['productName'].' · '.$incoming['productSku'] }}</p><p>Buying value: {{ $currency }}{{ number_format((float) $incoming['buyingPrice'], 2) }} · will be in stock</p></div><div class="flex gap-2"><button type="button" wire:click="openExchange" class="font-semibold text-indigo-700 underline">Edit incoming product</button><button type="button" wire:click="removeExchange" class="font-semibold text-rose-700 underline">Remove exchange</button></div></div>
            </div>
        @endif
        <section class="pos-search-card rounded-xl border bg-white p-4 shadow-sm">
            <div class="mb-3 flex items-center justify-between gap-3"><span class="pos-step">01 / SELECT PRODUCT</span><span class="pos-scanner-ready"><span aria-hidden="true"></span>Scanner ready <x-pos-kbd :combo="$shortcuts['search']" /></span></div>
            <form wire:submit="scanProduct"><label for="pos-product-search" class="text-sm font-semibold">Scan / search products</label><div class="mt-2 flex gap-2"><input id="pos-product-search" data-pos-action="search" type="search" wire:model.live.debounce.250ms="phoneSearch" placeholder="IMEI, model, SKU, shop / person name or phone…" class="min-w-0 flex-1 rounded-lg border-slate-300"><button class="rounded-lg bg-indigo-600 px-4 text-sm font-semibold text-white">Find</button></div></form>
            @error('phoneSearch')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
            @error('accessorySearch')<p class="mt-2 text-sm text-rose-600">{{ $message }}</p>@enderror
            <div class="max-h-72 overflow-y-auto divide-y">
            @if($searchIdentity && !$phoneResults->contains('id',$searchIdentity->id))<button type="button" wire:click="selectScannedPhone({{ $searchIdentity->id }})" class="w-full p-3 text-left text-sm hover:bg-indigo-50">{{ $searchIdentity->displayName() }} · {{ $searchIdentity->primaryIdentifier() }}<span class="block text-xs text-amber-700">{{ $searchIdentity->current_custody->label() }} · Select to view actions</span></button>@endif
            @foreach($deliveryResults as $out)
                <button type="button" wire:click="openDeliveryPhone({{ $out->id }})" class="block w-full rounded-lg bg-amber-50 p-3 text-left text-sm hover:bg-amber-100">
                    <span class="font-semibold">{{ $out->phone->displayName() }} · {{ $out->phone->primaryIdentifier() }}</span>
                    <span class="block text-xs text-amber-900">{{ $out->customer->name }} · {{ $out->customer->phone }} · {{ $out->status === 'OUT' ? 'With shop / person · return or mark sold' : 'Sold · collect remaining due' }} · {{ $currency }}{{ $out->status === 'OUT' ? $out->agreed_price : $out->sale?->due_total }}</span>
                </button>
            @endforeach
            @foreach($phoneResults as $result)<button type="button" wire:click="selectScannedPhone({{ $result->id }})" class="block w-full p-3 text-left text-sm hover:bg-indigo-50">{{ $result->displayName() }}<span class="block text-xs text-slate-500">{{ $result->primaryIdentifier() }} · Add to sale / select for transfer or repair</span></button>@endforeach
            @foreach($accessoryResults as $balance)<button type="button" wire:click="addAccessory({{ $balance->product_variant_id }})" class="block w-full p-3 text-left text-sm hover:bg-indigo-50">{{ $balance->variant?->displayName() }}<span class="block text-xs text-slate-500">Accessory · {{ $balance->qty_on_hand - $balance->qty_reserved }} available</span></button>@endforeach
            </div>
            @if($actionPhone)<div class="mt-2 rounded-lg bg-indigo-50 p-3 text-sm"><strong>{{ $actionPhone->displayName() }}</strong><p class="break-all text-xs">{{ $actionPhone->primaryIdentifier() }} · {{ $actionPhone->current_custody->label() }} · {{ $actionPhone->currentUnit?->name }}</p><p class="mt-1 text-xs text-indigo-700">Choose an action below Post sale.</p></div>@endif
        </section>

        <div class="pos-cart overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex items-center justify-between border-b border-slate-100 px-4 py-2.5">
                <h2 class="text-sm font-semibold text-slate-800">Sale items</h2>
                <div class="flex flex-wrap items-center gap-2"><span class="text-xs text-slate-500">{{ count($lines) }} line(s)</span>
                @can('stock.transfer.approve')
                    <button type="button" wire:click="selectAllTransferPhones" class="rounded border px-2 py-1 text-xs">Select all phones</button>

                @endcan
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-slate-200 text-sm">
                    <thead class="bg-slate-50 text-left text-[10px] uppercase tracking-wider text-slate-500">
                        <tr>
                            <th class="px-3 py-2 font-semibold">Item</th>
                            <th class="px-3 py-2 font-semibold">IMEI / SKU</th>
                            <th class="px-2 py-2 text-right font-semibold">Qty</th>
                            <th class="px-2 py-2 text-right font-semibold">Price</th>
                            <th class="px-2 py-2 text-right font-semibold">Discount</th>
                            <th class="px-2 py-2 text-right font-semibold">Total</th>
                            <th class="px-2 py-2"></th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        @forelse ($lines as $index => $line)
                            @php
                                $price = is_numeric($line['unit_price']) ? (float) $line['unit_price'] : 0;
                                $discount = is_numeric($line['discount']) ? (float) $line['discount'] : 0;
                                $lineTotal = ($price * (int) $line['quantity']) - $discount;
                            @endphp
                            <tr wire:key="pos-line-{{ $line['line_type'] }}-{{ $line['reference_id'] }}" class="align-top">
                                <td class="px-3 py-2">
                                    <div class="flex items-start gap-2">@if($line['line_type']==='PHONE')<input type="checkbox" wire:model.live="selectedPhoneIds" value="{{ $line['reference_id'] }}" aria-label="Select {{ $line['identifier'] }} for transfer" class="mt-1 rounded border-slate-300">@endif<p class="font-medium text-slate-800">{{ $line['description'] }}</p></div>
                                    <p class="text-[10px] uppercase tracking-wide text-slate-400">{{ $line['line_type'] }}</p>
                                    @if (filled($line['reference_buy_price'] ?? null))<p class="text-[10px] text-slate-500">Reference buy: {{ $currency }}{{ number_format((float) $line['reference_buy_price'], 2) }}</p>@endif
                                </td>
                                <td class="px-3 py-2 font-mono text-xs text-slate-600">{{ $line['identifier'] ?? '—' }}</td>
                                <td class="px-2 py-2 text-right">
                                    @if ($line['line_type'] === 'PHONE')
                                        <span class="tabular-nums">1</span>
                                    @else
                                        <input type="number" min="1" @if($line['stock'] ?? null) max="{{ $line['stock'] }}" @endif wire:model.live="lines.{{ $index }}.quantity" class="w-16 rounded border-slate-300 px-1 py-0.5 text-right text-xs" aria-label="Quantity">
                                    @endif
                                    @error("lines.{$index}.quantity") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-2 py-2 text-right">
                                    <input type="text" inputmode="decimal" wire:model.live="lines.{{ $index }}.unit_price" class="w-24 rounded border-slate-300 px-1 py-0.5 text-right text-xs tabular-nums" aria-label="Unit price">
                                    @if(isset($sellingPriceWarnings[$index]))<p role="alert" class="mt-1 max-w-52 text-xs font-semibold text-rose-700">{{ $sellingPriceWarnings[$index] }}</p>@endif
                                    @error("lines.{$index}.unit_price") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-2 py-2 text-right">
                                    <input type="text" inputmode="decimal" wire:model.live="lines.{{ $index }}.discount" class="w-20 rounded border-slate-300 px-1 py-0.5 text-right text-xs tabular-nums" aria-label="Line discount">
                                    @error("lines.{$index}.discount") <p class="text-[10px] text-rose-600">{{ $message }}</p> @enderror
                                </td>
                                <td class="px-2 py-2 text-right font-semibold tabular-nums text-slate-800">{{ $currency }}{{ number_format($lineTotal, 2) }}</td>
                                <td class="px-2 py-2 text-right">
                                    <div class="flex items-center justify-end gap-1">
                                        <button type="button" wire:click="openLineEditor({{ $index }})" class="rounded border border-slate-300 px-2 py-1 text-xs font-semibold text-slate-700 hover:bg-slate-50">Edit</button>
                                        <button type="button" wire:click="removeLine({{ $index }})" class="rounded px-2 py-1 text-xs font-semibold text-rose-600 hover:bg-rose-50">✕</button>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-12 text-center">
                                    <p class="text-sm font-medium text-slate-700">The invoice is empty.</p>
                                    <p class="mt-1 text-xs text-slate-500">Scan an IMEI or search a model/accessory above to add the first line.</p>
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>


    </div>

    <aside class="pos-checkout min-w-0 space-y-3">
        <div class="pos-payment-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm">
            <div class="flex items-center justify-between">
                <h2 class="text-sm font-semibold text-slate-800"><span class="pos-step block mb-1">02 / CHECKOUT</span>Invoice summary</h2>
                <span class="text-xs text-slate-500">{{ count($lines) }} items</span>
            </div>

            <dl class="mt-3 space-y-1.5 text-sm">
                <div class="flex justify-between text-slate-600"><dt>Subtotal after line discounts</dt><dd class="tabular-nums">{{ $currency }}{{ number_format((float) $totals['subtotal']->amount, 2) }}</dd></div>
                <div class="flex justify-between text-slate-600"><dt>Line discounts</dt><dd class="tabular-nums">{{ $currency }}{{ number_format((float) $totals['line_discount']->amount, 2) }}</dd></div>
                <div>
                    <label for="pos-invoice-discount" class="flex items-center justify-between text-xs font-medium text-slate-500">Invoice discount ({{ $currency }}) <x-pos-kbd :combo="$shortcuts['invoice_discount']" /></label>
                    <input id="pos-invoice-discount" data-pos-action="invoice_discount" type="text" inputmode="decimal" wire:model.live="invoiceDiscount" class="mt-1 w-full rounded-lg border-slate-300 py-1 text-right text-sm tabular-nums focus:border-indigo-500 focus:ring-indigo-500">
                    @error('invoiceDiscount') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="flex justify-between border-t border-slate-100 pt-2 text-base font-semibold text-slate-900"><dt>Total</dt><dd class="tabular-nums">{{ $currency }}{{ number_format((float) $totals['total']->amount, 2) }}</dd></div>
                @unless ($exchangeEnabled)
                <div class="flex justify-between text-slate-600"><dt>Paid now</dt><dd class="tabular-nums">{{ $currency }}{{ number_format((float) $totals['paid']->amount, 2) }}</dd></div>
                <div class="flex justify-between font-semibold {{ $totals['due']->isPositive() ? 'text-rose-700' : 'text-slate-700' }}"><dt>Due</dt><dd class="tabular-nums">{{ $currency }}{{ number_format((float) $totals['due']->amount, 2) }}</dd></div>
                @endunless
            </dl>

            @unless ($exchangeEnabled)
            <div class="mt-3 flex gap-1.5" role="group" aria-label="Exact payment selection">
                @foreach(['CASH'=>'Exact cash','BANK_TRANSFER'=>'Exact bank','BKASH'=>'Exact bKash'] as $exactMethod=>$exactLabel)
                    @php($exactAction = ['CASH' => 'exact_cash', 'BANK_TRANSFER' => 'exact_bank', 'BKASH' => 'exact_bkash'][$exactMethod])
                    <button type="button" data-pos-action="{{ $exactAction }}" title="{{ $shortcuts[$exactAction] ?? '' }}" wire:click="setExactPayment('{{ $exactMethod }}')" wire:loading.attr="disabled" aria-pressed="{{ $activeExactMethod === $exactMethod ? 'true' : 'false' }}" @class(['flex-1 rounded-lg border px-2 py-1.5 text-[11px] font-semibold', 'border-indigo-600 bg-indigo-600 text-white' => $activeExactMethod === $exactMethod, 'border-slate-300 bg-white text-slate-700 hover:bg-slate-50' => $activeExactMethod !== $exactMethod])>{{ $exactLabel }}</button>
                @endforeach
            </div>

            <div class="mt-3 space-y-2">
                @foreach ($payments as $index => $payment)
                    <div class="rounded-lg border border-slate-200 p-2" wire:key="payment-{{ $paymentVersion }}-{{ $index }}">
                        <div class="grid grid-cols-[minmax(0,1fr)_80px_auto] gap-1.5">
                            <select wire:model.live="payments.{{ $index }}.method" wire:change="selectPaymentMethod({{ $index }}, $event.target.value)" class="min-w-0 w-full rounded border-slate-300 py-1 text-xs focus:border-indigo-500 focus:ring-indigo-500" aria-label="Payment method">
                                @foreach ($paymentMethods as $method)
                                    <option value="{{ $method->value }}">{{ $method->label() }}</option>
                                @endforeach
                            </select>
                            <input type="text" inputmode="decimal" wire:model.live="payments.{{ $index }}.amount" placeholder="0.00" class="min-w-0 w-full rounded border-slate-300 px-1.5 py-1 text-right text-xs tabular-nums focus:border-indigo-500 focus:ring-indigo-500" aria-label="Payment amount">
                            <button type="button" wire:click="removePayment({{ $index }})" class="rounded px-1 text-xs text-rose-600 hover:bg-rose-50">✕</button>
                        </div>
                        <input type="text" wire:model="payments.{{ $index }}.reference" placeholder="{{ ($payment['method'] ?? 'CASH') === 'BKASH' ? 'bKash transaction ID (optional)' : (($payment['method'] ?? 'CASH') === 'BANK_TRANSFER' ? 'Bank reference (optional)' : 'Reference (optional)') }}" class="mt-1 w-full rounded border-slate-300 px-1.5 py-1 text-[11px] focus:border-indigo-500 focus:ring-indigo-500">
                        @error("payments.{$index}.amount") <p class="mt-1 text-[10px] text-rose-600">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                <button type="button" data-pos-action="split_payment" wire:click="addPayment" class="flex w-full items-center justify-center gap-2 rounded-lg border border-dashed border-slate-300 py-1.5 text-[11px] font-semibold text-slate-600 hover:bg-slate-50">+ Split payment <x-pos-kbd :combo="$shortcuts['split_payment']" /></button>
            </div>

            @endunless
            @if ($exchangeEnabled)
                <div class="mt-3 space-y-3 rounded-lg border border-indigo-200 bg-indigo-50 p-3 text-sm">
                    <p class="font-semibold text-indigo-900">Exchange settlement</p>
                    <p>Incoming buying value: {{ $currency }}{{ number_format((float) $incoming['buyingPrice'], 2) }}</p>
                    <p class="font-semibold">{{ $exchangeDifference->isPositive() ? 'Customer adds' : ($exchangeDifference->isNegative() ? 'From counter · pay customer' : 'Even exchange') }}: {{ $currency }}{{ number_format(abs((float) $exchangeDifference->amount), 2) }}</p>
                    <div><label for="exchange-direction" class="text-xs font-semibold">Money direction · automatic</label><input id="exchange-direction" type="text" readonly value="{{ $exchangeDirection === 'COUNTER' ? 'Shop pays from counter' : ($exchangeDirection === 'CUSTOMER' ? 'Customer pays' : 'Even exchange · no money') }}" class="mt-1 w-full rounded-lg border-slate-300 bg-slate-50 text-sm"></div>
                    @if ($exchangeDirection !== 'EVEN')
                        <p class="text-xs text-indigo-800">Split the payment across Cash, Bank, bKash or another method.</p>
                        @foreach ($exchangePayments as $index => $payment)
                            <div wire:key="exchange-payment-{{ $payment['key'] ?? $index }}" class="space-y-2 rounded-lg border border-indigo-200 bg-white p-2">
                                <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,1fr)_auto] items-center gap-2">
                                    <select wire:model.live="exchangePayments.{{ $index }}.method" aria-label="Exchange payment method {{ $index + 1 }}" class="min-w-0 rounded-lg border-slate-300 text-xs">@foreach ($paymentMethods as $method)<option value="{{ $method->value }}">{{ $method->label() }}</option>@endforeach</select>
                                    <input wire:model.live.debounce.300ms="exchangePayments.{{ $index }}.amount" inputmode="decimal" placeholder="0.00" aria-label="Exchange payment amount {{ $index + 1 }}" class="min-w-0 rounded-lg border-slate-300 text-right text-xs">
                                    <button type="button" wire:click="removeExchangePayment({{ $index }})" aria-label="Remove exchange payment {{ $index + 1 }}" class="rounded px-1 py-2 text-rose-700">×</button>
                                </div>
                                <input wire:model="exchangePayments.{{ $index }}.reference" maxlength="120" placeholder="Reference / transaction ID (optional)" aria-label="Exchange payment reference {{ $index + 1 }}" class="w-full rounded-lg border-slate-300 text-xs">
                                @foreach (['method', 'amount', 'reference'] as $paymentField) @error('exchangePayments.'.$index.'.'.$paymentField)<p class="text-xs text-rose-600">{{ $message }}</p>@enderror @endforeach
                            </div>
                        @endforeach
                        <button type="button" wire:click="addExchangePayment" class="w-full rounded-lg border border-dashed border-indigo-300 px-3 py-2 text-xs font-semibold text-indigo-700">+ Add payment method</button>
                    @endif
                    @error('exchangePayments')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                    <div class="flex justify-between text-xs font-semibold"><span>Total {{ $exchangeDirection === 'COUNTER' ? 'paid from counter' : 'payment' }}</span><span>{{ $currency }}{{ $exchangePaid->formatted() }}</span></div>
                    <div class="flex justify-between text-xs font-semibold {{ $exchangeRemaining->isZero() ? 'text-green-700' : 'text-rose-700' }}"><span>{{ $exchangeRemaining->isNegative() ? 'Over by' : 'Remaining to enter' }}</span><span>{{ $currency }}{{ $exchangeRemaining->isNegative() ? \App\Support\Money::zero()->sub($exchangeRemaining)->formatted() : $exchangeRemaining->formatted() }}</span></div>
                    <p class="text-xs text-indigo-800">Walk-in or registered customers can exchange. Payments must match the difference; who pays is calculated automatically.</p>
                    @error('exchange')<p class="text-xs text-rose-700">{{ $message }}</p>@enderror
                </div>
            @endif
            @include('livewire.pos.repayment-plan')

            @error('sale')
                <p class="mt-3 rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-700">{{ $message }}</p>
            @enderror

            @if (! $exchangeEnabled && $totals['due']->isPositive() && ! $selectedCustomer)
                <p class="mt-2 rounded-lg bg-amber-50 px-3 py-2 text-[11px] text-amber-800">A registered customer is required for the remaining due.</p>
            @endif
            @if (! $exchangeEnabled && $totals['due']->isNegative())
                <p class="mt-2 rounded-lg bg-rose-50 px-3 py-2 text-[11px] text-rose-700">Payments exceed the total. Reduce a tender before posting.</p>
            @endif

            @if($sellingPriceWarnings !== [])<p role="alert" class="mt-3 rounded-lg bg-rose-50 p-3 text-xs font-semibold text-rose-700">Selling price is below total cost for one or more products. Increase the price or reduce discounts before posting.</p>@endif
            <button type="button" data-pos-action="post_sale" data-pos-disabled-hint="Add items, fix prices or pick a customer before posting." wire:click="complete" wire:loading.attr="disabled" @if($totals['due']->isPositive()) wire:confirm="This is a due sale of {{ $currency }}{{ number_format((float) $totals['due']->amount, 2) }}. The customer will owe this balance. Accept to post the sale." @endif @disabled($lines === [] || $sellingPriceWarnings !== [] || ($totals['due']->isPositive() && ! $selectedCustomer)) class="pos-post-button mt-3 w-full rounded-xl bg-indigo-600 px-4 py-3 text-sm font-bold text-white shadow-sm hover:bg-indigo-700 disabled:cursor-not-allowed disabled:bg-slate-300">
                <span wire:loading.remove wire:target="complete">{{ $exchangeEnabled ? 'Post exchange' : 'Post sale' }} · {{ $currency }}{{ number_format((float) $totals['total']->amount, 2) }}</span>
                <span wire:loading wire:target="complete">Posting…</span>
                <x-pos-kbd :combo="$shortcuts['post_sale']" class="is-dark" />
            </button>
            <div class="mt-3 space-y-2 border-t pt-3" aria-label="Scanned phone actions">
            <p class="pos-step">OTHER PRODUCT ACTIONS</p>
            @canany(['stock.transfer.create', 'pos.sell', 'payment.collect'])
                <button type="button" data-pos-action="handoff" data-pos-disabled-hint="Scan or select a phone first." wire:click="openScannedPhoneActions" @disabled(!$actionPhone) class="pos-handoff-button w-full rounded-xl px-4 py-3 text-sm font-semibold disabled:opacity-50">{{ $actionPhone?->current_custody === \App\Enums\Custody::AtExternalParty ? 'Return / mark sold · shop or person' : 'Send to shop / person · collect due' }} <span aria-hidden="true">↗</span></button>
                <p class="text-xs text-slate-500">{{ $actionPhone ? $actionPhone->displayName().' · '.$actionPhone->primaryIdentifier() : 'Scan or select a phone to enable these actions.' }}</p>
            @endcanany
            @can('inventory.view')<button type="button" data-pos-action="labels" data-pos-disabled-hint="Add products to the sale first." wire:click="openLabels" @disabled(!$labelProducts) class="w-full rounded-lg border border-slate-300 px-3 py-3 text-sm font-semibold text-slate-800 disabled:opacity-40">Barcode / sticker labels ({{ count($labelProducts) }})</button>@endcan
            @if($actionPhone && $actionPhone->current_custody === \App\Enums\Custody::AtRepairVendor)
                @can('repair.receive')<button wire:click="returnScannedRepair" class="w-full rounded-lg bg-green-700 px-3 py-3 font-semibold text-white">Return to unit</button>@endcan
            @else
                <div class="grid grid-cols-2 gap-2">@can('stock.transfer.create')@can('stock.transfer.approve')<button type="button" data-pos-action="transfer" data-pos-disabled-hint="Scan or select a phone first." wire:click="transferCurrentPhone" @disabled(!$actionPhone && !$selectedPhoneIds) class="rounded-lg border border-indigo-300 px-3 py-3 text-sm font-semibold text-indigo-700 disabled:opacity-40">Unit transfer{{ count($selectedPhoneIds) ? ' ('.count($selectedPhoneIds).')' : '' }}</button>@endcan @endcan
                @can('repair.create')<button type="button" data-pos-action="repair" data-pos-disabled-hint="Scan an available phone first." wire:click="repairCurrentPhone" @disabled(!$actionPhone || !$actionPhone->isSellable()) class="rounded-lg border border-amber-300 px-3 py-3 text-sm font-semibold text-amber-800 disabled:opacity-40">In repair</button>@endcan</div>

            @endif
            </div>
        </div>

        @include('livewire.pos.recent-transactions')

        <div class="rounded-xl border border-slate-200 bg-white p-3 shadow-sm">
            <label for="pos-notes" class="text-[11px] font-semibold uppercase tracking-wide text-slate-500">Invoice note</label>
            <textarea id="pos-notes" data-pos-action="notes" wire:model="notes" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-xs focus:border-indigo-500 focus:ring-indigo-500" placeholder="Warranty, accessories included, etc."></textarea>
        </div>
    </aside>

    <div x-show="helpOpen" x-cloak x-transition.opacity class="fixed inset-0 z-[60] flex items-center justify-center bg-slate-950/55 p-4 backdrop-blur-sm" @keydown.escape.window="helpOpen = false" @click.self="helpOpen = false">
        <section class="pos-help-panel" role="document" aria-labelledby="pos-help-title">
            <header class="flex items-start justify-between gap-3">
                <div><p class="pos-eyebrow">KEYBOARD</p><h2 id="pos-help-title" class="text-lg font-bold tracking-tight text-slate-900">POS shortcuts</h2><p class="text-xs text-slate-500">Work the whole counter without the mouse. Function keys work even while typing.</p></div>
                <button type="button" @click="helpOpen = false" class="rounded-lg border border-slate-200 px-2.5 py-1.5 text-xs font-semibold text-slate-600 hover:bg-slate-50">Close · Esc</button>
            </header>
            <div class="mt-4 grid gap-4 sm:grid-cols-2">
                @foreach ($shortcutGroups as $group => $actions)
                    <div>
                        <h3 class="mb-1 text-[10px] font-bold uppercase tracking-[.14em] text-slate-400">{{ $group }}</h3>
                        <ul class="divide-y divide-slate-100">
                            @foreach ($actions as $action)
                                <li class="flex items-center justify-between gap-3 py-1.5 text-sm text-slate-700"><span>{{ $action['label'] }}</span>@if(filled($shortcuts[$action['key']] ?? ''))<x-pos-kbd :combo="$shortcuts[$action['key']]" />@else<span class="text-xs text-slate-400">Off</span>@endif</li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
            @can('settings.manage')<a href="{{ route('settings.index') }}#shortcuts" class="mt-4 inline-flex items-center gap-1 text-xs font-semibold text-indigo-700 hover:underline">Change shortcuts in Settings →</a>@endcan
        </section>
    </div>
    <div x-show="toast" x-cloak x-transition class="pos-toast" role="status" x-text="toast"></div>

    @if ($stockEntryOpen)
        <div wire:key="pos-stock-entry-{{ $stockEntryVersion }}" class="fixed inset-0 z-50 overflow-y-auto bg-slate-900/60 p-2 sm:p-5" role="dialog" aria-modal="true" aria-labelledby="quick-stock-title" x-data x-on:keydown.escape.window="$wire.closeStockEntry()">
            <section class="mx-auto max-w-[1600px] rounded-xl bg-white shadow-xl">
                <header class="sticky top-0 z-10 flex items-start justify-between gap-3 rounded-t-xl border-b border-slate-200 bg-white px-4 py-3">
                    <div><h2 id="quick-stock-title" class="text-base font-semibold text-slate-900">Quick stock entry</h2><p class="mt-1 text-xs text-slate-500">Add phones or accessories without leaving POS. Your sale cart and payments stay in place.</p></div>
                    <button type="button" wire:click="closeStockEntry" aria-label="Close quick stock entry" class="shrink-0 rounded-lg border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700">Close · Back to POS</button>
                </header>
                <div class="min-w-0 p-3 sm:p-5">
                    <livewire:inventory.quick-stock-entry :entry-mode="$stockEntryMode" :receiving-unit="$unitId" :key="'quick-stock-'.$unitId.'-'.$stockEntryVersion" />
                </div>
            </section>
        </div>
    @endif

    @if ($editingLineIndex !== null && isset($lines[$editingLineIndex]))
        <div class="fixed inset-0 z-50 flex items-center justify-center overflow-y-auto bg-slate-900/60 p-4" role="dialog" aria-modal="true" aria-labelledby="pos-line-edit-title">
            <form wire:submit="saveLineEditor" class="w-full max-w-lg space-y-4 rounded-xl bg-white p-5 shadow-xl">
                <div class="flex items-start justify-between gap-3"><div><h2 id="pos-line-edit-title" class="text-base font-semibold text-slate-900">Edit sale line</h2><p class="mt-1 text-sm text-slate-500">{{ $lines[$editingLineIndex]['description'] }} · {{ $lines[$editingLineIndex]['identifier'] ?? '—' }}</p></div><button type="button" wire:click="cancelLineEditor" class="rounded border px-3 py-1 text-sm">Close</button></div>
                <label class="block text-sm font-semibold text-slate-700">Sale / asking price ({{ $currency }})<input type="text" inputmode="decimal" wire:model="editSalePrice" class="mt-1 w-full rounded-lg border-slate-300 text-right text-sm">@error('editSalePrice')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</label>
                <label class="block text-sm font-semibold text-slate-700">Reference buying price ({{ $currency }})<input type="text" inputmode="decimal" wire:model="editReferenceBuyPrice" placeholder="Optional · customer-facing only" class="mt-1 w-full rounded-lg border-slate-300 text-right text-sm">@error('editReferenceBuyPrice')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror</label>
                <p class="rounded-lg bg-amber-50 p-3 text-xs text-amber-900">The reference buying price is only shown for the customer/negotiation. It does <strong>not</strong> change the real inventory cost, supplier purchase, supplier payable or accounting. The sale/asking price is the amount used on this invoice.</p>
                <div class="flex justify-end gap-2"><button type="button" wire:click="cancelLineEditor" class="rounded-lg border border-slate-300 px-4 py-2 text-sm font-semibold text-slate-700">Cancel</button><button type="submit" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Update line</button></div>
            </form>
        </div>
    @endif

    @include('livewire.pos.exchange-modal')

    @if ($customerModalOpen)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/60 p-4 pt-20">
            <form wire:submit="saveCustomer" class="w-full max-w-md rounded-xl bg-white p-5 shadow-xl">
                <h2 class="text-base font-semibold text-slate-900">New customer</h2>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2">
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Name</label>
                        <input type="text" wire:model="customerName" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('customerName') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Phone</label>
                        <input type="text" wire:model="customerPhone" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('customerPhone')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                    </div>
                    <details class="sm:col-span-2"><summary class="cursor-pointer text-xs font-semibold text-slate-500">Optional: shop type, credit limit and address</summary><div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Type</label>
                        <select wire:model.live="customerType" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="PERSON">Person</option>
                            <option value="SHOP">Shop / wholesale</option>
                        </select>
                    </div>

                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Credit limit ({{ $currency }})</label>
                        <input type="text" inputmode="decimal" wire:model="customerCreditLimit" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('customerCreditLimit') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div class="sm:col-span-2">
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Address</label>
                        <input type="text" wire:model="customerAddress" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    </div></details>
                </div>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="$set('customerModalOpen', false)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Create customer</button>
                </div>
            </form>
        </div>
    @endif
</div>
