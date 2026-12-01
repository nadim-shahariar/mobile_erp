<div class="space-y-4 report-page">
    <style>
        .report-page .report-table th, .report-page .report-table td { border: 1px solid #e2e8f0; }
        @media print {
            .erp-sidebar, .erp-topbar, .no-print { display: none !important; }
            .lg\:pl-64 { padding-left: 0 !important; }
            .erp-main { max-width: none !important; padding: 0 !important; }
            body { background: #fff !important; }
            .report-page { font-size: 10px; }
            .report-page .report-table { font-size: 9px; }
            .report-page .report-table th, .report-page .report-table td { padding: 4px !important; }
            .report-page .report-card { box-shadow: none !important; border: 1px solid #cbd5e1 !important; break-inside: avoid; }
            @page { size: A4 landscape; margin: 10mm; }
        }
    </style>

    <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <p class="text-[10px] font-semibold uppercase tracking-[.16em] text-indigo-600">Business reports</p>
            <h1 class="mt-1 text-2xl font-bold tracking-tight text-slate-900">Reports</h1>
            <p class="mt-1 text-sm text-slate-500">{{ $company['name'] }} · {{ $range[2] }} to {{ $range[3] }} · {{ collect($units)->firstWhere('id', (int) $unit)?->name ?? 'All assigned units' }}</p>
        </div>
        <button type="button" onclick="window.print()" class="no-print rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm">Print / PDF</button>
    </div>

    <div class="no-print grid gap-2 rounded-xl border border-slate-200 bg-white p-3 shadow-sm md:grid-cols-3 xl:grid-cols-6">
        <label class="text-xs font-semibold text-slate-600">Report
            <select wire:model.live="report" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="overview">Overview · all activity</option>
                <option value="sales">Sales</option>
                <option value="purchases">Purchases</option>
                <option value="dues">Customer dues</option>
                <option value="expenses">Expenses</option>
                <option value="collections">Customer collections</option>
                <option value="supplier_payments">Supplier payments</option>
                <option value="stock">Current stock valuation</option>
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600">Branch
            <select wire:model.live="unit" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="all">All assigned units</option>
                @foreach ($units as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600">Period
            <select wire:model.live="period" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="today">Today</option>
                <option value="week">This week</option>
                <option value="month">This month</option>
                <option value="last_month">Last month</option>
                <option value="year">This year</option>
                <option value="custom">Custom dates</option>
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600">Group
            <select wire:model.live="group" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
                <option value="day">Day wise</option>
                <option value="month">Month wise</option>
                <option value="year">Year wise</option>
            </select>
        </label>
        <label class="text-xs font-semibold text-slate-600">From
            <input type="date" wire:model.live="from" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
        </label>
        <label class="text-xs font-semibold text-slate-600">To
            <input type="date" wire:model.live="to" class="mt-1 w-full rounded-lg border-slate-300 text-sm">
        </label>
        @error('from')<p class="text-xs text-rose-600 md:col-span-3">{{ $message }}</p>@enderror
        @error('to')<p class="text-xs text-rose-600 md:col-span-3">{{ $message }}</p>@enderror
    </div>

    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-6">
        <div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Sales</p><p class="mt-1 text-xl font-bold text-slate-900">{{ $currency }}{{ $summary['sales']->formatted() }}</p><p class="text-xs text-slate-500">{{ number_format($summary['sales_count']) }} invoice(s)</p></div>
        <div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Purchases</p><p class="mt-1 text-xl font-bold text-slate-900">{{ $currency }}{{ $summary['purchases']->formatted() }}</p><p class="text-xs text-slate-500">{{ number_format($summary['purchase_count']) }} received</p></div>
        <div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Customer due</p><p class="mt-1 text-xl font-bold text-rose-700">{{ $currency }}{{ $summary['dues']->formatted() }}</p><p class="text-xs text-slate-500">Outstanding now</p></div>
        <div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Collections</p><p class="mt-1 text-xl font-bold text-emerald-700">{{ $currency }}{{ $summary['collections']->formatted() }}</p><p class="text-xs text-slate-500">Customer receipts</p></div>
        <div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Expenses</p><p class="mt-1 text-xl font-bold text-amber-700">{{ $currency }}{{ $summary['expenses']->formatted() }}</p><p class="text-xs text-slate-500">Operating expenses</p></div>
        @if ($canSeeCost)<div class="report-card rounded-xl border border-slate-200 bg-white p-4 shadow-sm"><p class="text-[10px] font-semibold uppercase tracking-wide text-slate-500">Gross profit</p><p class="mt-1 text-xl font-bold {{ $summary['profit']->isNegative() ? 'text-rose-700' : 'text-emerald-700' }}">{{ $currency }}{{ $summary['profit']->formatted() }}</p><p class="text-xs text-slate-500">Sales − cost of goods</p></div>@endif
    </div>

    @if ($report === 'overview')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Activity by {{ $group }}</h2><span class="text-xs text-slate-500">Sales, purchases, expenses and collections in one view</span></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Period</th><th class="p-3 text-right">Sales</th><th class="p-3 text-right">Purchases</th><th class="p-3 text-right">Expenses</th><th class="p-3 text-right">Collections</th>@if ($canSeeCost)<th class="p-3 text-right">Gross profit</th>@endif</tr></thead><tbody>
                @forelse ($grouped as $row)<tr class="border-t border-slate-100"><td class="p-3 font-medium">{{ $row['label'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['sales'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['purchases'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['expenses'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['collections'])->formatted() }}</td>@if ($canSeeCost)<td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['profit'])->formatted() }}</td>@endif</tr>@empty<tr><td colspan="{{ $canSeeCost ? 6 : 5 }}" class="p-8 text-center text-slate-500">No activity in this period.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif

    @if ($report === 'sales')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Sales detail</h2><p class="text-xs text-slate-500">{{ $sales->count() }} invoice(s) · {{ $range[2] }} to {{ $range[3] }}</p></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Invoice</th><th class="p-3">Customer</th><th class="p-3 text-right">Total</th><th class="p-3 text-right">Paid</th><th class="p-3 text-right">Due</th>@if ($canSeeCost)<th class="p-3 text-right">Gross profit</th>@endif</tr></thead><tbody>
                @forelse ($sales as $row)<tr class="border-t border-slate-100"><td class="p-3 whitespace-nowrap">{{ $row['date'] }}</td><td class="p-3 font-medium">{{ $row['invoice'] }}</td><td class="p-3">{{ $row['customer'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['total'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['paid'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['due'])->formatted() }}</td>@if ($canSeeCost)<td class="p-3 text-right tabular-nums {{ \App\Support\Money::of($row['profit'])->isNegative() ? 'text-rose-700' : 'text-emerald-700' }}">{{ $currency }}{{ \App\Support\Money::of($row['profit'])->formatted() }}</td>@endif</tr>@empty<tr><td colspan="{{ $canSeeCost ? 7 : 6 }}" class="p-8 text-center text-slate-500">No sales in this period.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif

    @if ($report === 'purchases')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Purchase detail</h2><p class="text-xs text-slate-500">{{ $purchases->count() }} received purchase(s)</p></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Document</th><th class="p-3">Supplier</th><th class="p-3 text-right">Total</th><th class="p-3 text-right">Paid</th><th class="p-3 text-right">Due</th></tr></thead><tbody>
                @forelse ($purchases as $row)<tr class="border-t border-slate-100"><td class="p-3">{{ $row['date'] }}</td><td class="p-3 font-medium">{{ $row['document'] }}</td><td class="p-3">{{ $row['supplier'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['total'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['paid'])->formatted() }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['due'])->formatted() }}</td></tr>@empty<tr><td colspan="6" class="p-8 text-center text-slate-500">No purchases in this period.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif

    @if ($report === 'dues')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Customer dues</h2><p class="text-xs text-slate-500">Invoices posted in this period that still have an outstanding balance</p></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Invoice</th><th class="p-3">Customer</th><th class="p-3">Phone</th><th class="p-3 text-right">Due</th><th class="p-3">Next installment</th></tr></thead><tbody>
                @forelse ($dues as $row)<tr class="border-t border-slate-100"><td class="p-3 font-medium">{{ $row['invoice'] }}</td><td class="p-3">{{ $row['customer'] }}</td><td class="p-3">{{ $row['phone'] }}</td><td class="p-3 text-right tabular-nums text-rose-700">{{ $currency }}{{ \App\Support\Money::of($row['due'])->formatted() }}</td><td class="p-3">{{ $row['next_due'] ?? '—' }}@if($row['next_amount']) · {{ $currency }}{{ \App\Support\Money::of($row['next_amount'])->formatted() }}@if($row['overdue'])<span class="ml-1 font-semibold text-rose-700">overdue</span>@endif @endif</td></tr>@empty<tr><td colspan="5" class="p-8 text-center text-slate-500">No customer dues for this period.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif

    @if ($report === 'expenses')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Expense detail</h2><p class="text-xs text-slate-500">{{ $expenses->count() }} expense(s)</p></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Document</th><th class="p-3">Recipient</th><th class="p-3">Type</th><th class="p-3">Reason</th><th class="p-3 text-right">Amount</th></tr></thead><tbody>
                @forelse ($expenses as $row)<tr class="border-t border-slate-100"><td class="p-3">{{ $row['date'] }}</td><td class="p-3 font-medium">{{ $row['document'] }}</td><td class="p-3">{{ $row['recipient'] }}</td><td class="p-3">{{ $row['type'] }}</td><td class="p-3">{{ $row['reason'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['amount'])->formatted() }}</td></tr>@empty<tr><td colspan="6" class="p-8 text-center text-slate-500">No expenses in this period.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif

    @if ($report === 'collections' || $report === 'supplier_payments')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">{{ $report === 'collections' ? 'Customer collections' : 'Supplier payments' }}</h2></div>
            @if ($report === 'collections')
                <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Receipt</th><th class="p-3">Customer</th><th class="p-3">Account</th><th class="p-3 text-right">Amount</th></tr></thead><tbody>@forelse ($collections as $row)<tr class="border-t border-slate-100"><td class="p-3">{{ $row['date'] }}</td><td class="p-3 font-medium">{{ $row['receipt'] }}</td><td class="p-3">{{ $row['customer'] }}</td><td class="p-3">{{ $row['account'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['amount'])->formatted() }}</td></tr>@empty<tr><td colspan="5" class="p-8 text-center text-slate-500">No collections in this period.</td></tr>@endforelse</tbody></table>
            @else
                <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Date</th><th class="p-3">Supplier</th><th class="p-3">Reference</th><th class="p-3">Method</th><th class="p-3 text-right">Amount</th></tr></thead><tbody>@forelse ($supplierPayments as $row)<tr class="border-t border-slate-100"><td class="p-3">{{ $row['date'] }}</td><td class="p-3 font-medium">{{ $row['supplier'] }}</td><td class="p-3">{{ $row['reference'] }}</td><td class="p-3">{{ $row['method'] }}</td><td class="p-3 text-right tabular-nums">{{ $currency }}{{ \App\Support\Money::of($row['amount'])->formatted() }}</td></tr>@empty<tr><td colspan="5" class="p-8 text-center text-slate-500">No supplier payments in this period.</td></tr>@endforelse</tbody></table>
            @endif
        </div>
    @endif

    @if ($report === 'stock')
        <div class="report-card overflow-x-auto rounded-xl border border-slate-200 bg-white shadow-sm"><div class="border-b border-slate-100 px-4 py-3"><h2 class="font-semibold text-slate-900">Current stock valuation</h2><p class="text-xs text-slate-500">Current on-hand stock, not a historical snapshot</p></div>
            <table class="report-table w-full text-left text-sm"><thead class="bg-slate-50 text-[10px] uppercase tracking-wide text-slate-500"><tr><th class="p-3">Branch</th><th class="p-3 text-right">Available phones</th>@if ($canSeeCost)<th class="p-3 text-right">Phone cost value</th>@endif<th class="p-3 text-right">Accessory qty</th>@if ($canSeeCost)<th class="p-3 text-right">Accessory value</th>@endif</tr></thead><tbody>
                @forelse ($stock as $row)<tr class="border-t border-slate-100"><td class="p-3 font-medium">{{ $row['unit'] }}</td><td class="p-3 text-right">{{ number_format($row['phones']) }}</td>@if ($canSeeCost)<td class="p-3 text-right">{{ $currency }}{{ \App\Support\Money::of($row['phone_value'])->formatted() }}</td>@endif<td class="p-3 text-right">{{ number_format($row['accessory_qty']) }}</td>@if ($canSeeCost)<td class="p-3 text-right">{{ $currency }}{{ \App\Support\Money::of($row['accessory_value'])->formatted() }}</td>@endif</tr>@empty<tr><td colspan="5" class="p-8 text-center text-slate-500">No accessible stock.</td></tr>@endforelse
            </tbody></table>
        </div>
    @endif
</div>
