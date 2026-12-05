@php
    $user = auth()->user();
    $lots = (bool) \App\Models\Setting::get('features.purchase_lots', true);
    $supplierAccounts = (bool) \App\Models\Setting::get('features.supplier_accounts', true);

    // label, route name, active route patterns, icon, visible
    $groups = [
        'sales' => ['Sales & customers', [
            ['Sales & invoices', 'sales.index', ['sales.*', 'invoices.*'], 'receipt', $user->can('invoice.view')],
            ['Customers', 'customers.index', ['customers.*'], 'users', $user->can('customer.view')],
            ['Due collection & payment', 'dues.index', ['dues.*'], 'wallet', $user->can('payment.collect') || $user->can('purchase.approve')],
            ['Payment reminders', 'payment-reminders', ['payment-reminders'], 'clock', $user->can('invoice.view')],
        ]],
        'stock' => ['Stock', [
            ['Phone / iPad stock', 'inventory.index', ['inventory.index'], 'cube', $user->can('inventory.view')],
            ['Accessories stock', 'accessories.index', ['accessories.*'], 'tag', $user->can('inventory.view')],
            ['Add stock', 'inventory.create', ['inventory.create'], 'plus', $user->can('inventory.create')],
            ['Bulk stock entry', 'inventory.bulk', ['inventory.bulk'], 'cube', $user->can('inventory.import')],
            ['Excel import', 'imports.phones', ['imports.*'], 'upload', $user->can('inventory.import')],
            ['Transfers', 'transfers.index', ['transfers.*'], 'arrows', $user->can('stock.transfer.view')],
            ['IMEI history', 'imei.history', ['imei.history'], 'clock', $user->can('inventory.view')],
        ]],
        'purchasing' => ['Purchases & suppliers', [
            ['Purchases', 'purchases.index', ['purchases.*'], 'receipt', $user->can('purchase.view')],
            ['Lot orders & receive', 'purchase-lots', ['purchase-lots'], 'truck', $lots && $user->can('purchase.view')],
            ['Suppliers', 'suppliers.index', ['suppliers.*'], 'truck', $user->can('supplier.view')],
        ]],
        'reports' => ['Reports', [
            ['Business reports', 'reports.index', ['reports.*'], 'chart', $user->can('reports.sales')],
            ['Stock & profit sheet', 'product-sheet', ['product-sheet'], 'sheet', $user->can('reports.cost_profit') && $user->can('inventory.cost.view')],
        ]],
        'admin' => ['Shop management', [
            ['Models & categories', 'catalog.index', ['catalog.*'], 'tag', $user->can('catalog.view')],
            ['Staff & login access', 'staff.index', ['staff.index'], 'users', $user->can('staff.view')],
            ['Staff salary', 'staff.salary', ['staff.salary'], 'wallet', $user->can('payroll.run')],
            ['Shop settings & units', 'settings.index', ['settings.*'], 'cog', $user->can('settings.manage')],
        ]],
    ];

    $groups = collect($groups)
        ->map(fn ($group) => [$group[0], collect($group[1])->filter(fn ($item) => $item[4] && \Illuminate\Support\Facades\Route::has($item[1]))->values()])
        ->filter(fn ($group) => $group[1]->isNotEmpty());
    $activeGroup = $groups->search(fn ($group) => $group[1]->contains(fn ($item) => request()->routeIs(...$item[2])));
@endphp
<nav aria-label="Home navigation" class="erp-side-nav flex-1 overflow-y-auto px-3 py-4"
    x-data="{ open: JSON.parse(localStorage.getItem('erp.nav.open') || '{}'), active: @js($activeGroup ?: null),
        isOpen(key) { return key === this.active || this.open[key] !== false },
        toggle(key) { const wasOpen = this.isOpen(key); if (key === this.active) this.active = null; this.open[key] = ! wasOpen; localStorage.setItem('erp.nav.open', JSON.stringify(this.open)); } }">
    <div class="space-y-1">
        <x-erp.nav-item :href="route('dashboard')" :active="request()->routeIs('dashboard')" icon="home">Home</x-erp.nav-item>
        @can('pos.sell')<x-erp.nav-item :href="route('pos.index')" :active="request()->routeIs('pos.*')" icon="pos">POS terminal</x-erp.nav-item>@endcan
    </div>

    @foreach ($groups as $key => [$label, $items])
        <section class="erp-nav-group mt-4" wire:key="nav-group-{{ $key }}">
            <button type="button" @click="toggle('{{ $key }}')" :aria-expanded="isOpen('{{ $key }}') ? 'true' : 'false'" aria-controls="nav-group-{{ $key }}"
                class="erp-nav-group-toggle flex w-full items-center justify-between rounded-md px-3 py-1.5 text-left">
                <span>{{ $label }}</span>
                <svg class="h-3.5 w-3.5 shrink-0 transition-transform" :class="isOpen('{{ $key }}') ? 'rotate-90' : ''" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7" /></svg>
            </button>
            <div id="nav-group-{{ $key }}" x-show="isOpen('{{ $key }}')" class="mt-1 space-y-0.5">
                @foreach ($items as [$itemLabel, $itemRoute, $patterns, $icon])
                    <x-erp.nav-item :href="route($itemRoute)" :active="request()->routeIs(...$patterns)" :icon="$icon">{{ $itemLabel }}</x-erp.nav-item>
                @endforeach
            </div>
        </section>
    @endforeach
</nav>
