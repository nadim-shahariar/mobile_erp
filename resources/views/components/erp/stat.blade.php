@props(['label', 'value', 'hint' => null, 'emphasis' => false, 'featured'=>false, 'icon'=>'chart'])
<div {{ $attributes->merge(['class' => 'erp-stat '.($featured ? 'erp-stat-featured ' : '').'rounded-xl border border-slate-200 bg-white p-4 shadow-sm']) }}>
    <div class="flex items-center justify-between gap-2"><p class="erp-stat-label text-[11px] font-semibold uppercase tracking-wider text-slate-500">{{ $label }}</p><span class="erp-stat-icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6">@switch($icon)
@case('receipt')<path stroke-linecap="round" stroke-linejoin="round" d="M6 3h12v18l-3-2-3 2-3-2-3 2V3Zm3 5h6m-6 4h6"/>@break
@case('wallet')<path stroke-linecap="round" stroke-linejoin="round" d="M20 8V5a2 2 0 0 0-2-2L4 6v14h16V8H4m12 4h4v4h-4v-4Z"/>@break
@case('clock')<circle cx="12" cy="12" r="9"/><path stroke-linecap="round" d="M12 7v5l3 2"/>@break
@case('cube')<path stroke-linecap="round" stroke-linejoin="round" d="m12 3 9 5-9 5-9-5 9-5Zm-9 5v10l9 5 9-5V8m-9 5v10"/>@break
@case('truck')<path stroke-linecap="round" stroke-linejoin="round" d="M3 5h12v12H3V5Zm12 5h4l3 4v3h-7M6 20a2 2 0 1 0 0-4 2 2 0 0 0 0 4Zm12 0a2 2 0 1 0 0-4 2 2 0 0 0 0 4Z"/>@break
@case('users')<circle cx="9" cy="7" r="3"/><path stroke-linecap="round" d="M3 20v-3a6 6 0 0 1 12 0v3M17 4a3 3 0 0 1 0 6m2 10v-3a6 6 0 0 0-2-4"/>@break
@case('repair')<path stroke-linecap="round" stroke-linejoin="round" d="M14 6a5 5 0 0 0-6 6l-5 5a3 3 0 0 0 4 4l5-5a5 5 0 0 0 6-6l-3 3-4-4 3-3Z"/>@break
@default<path stroke-linecap="round" stroke-linejoin="round" d="M4 17V7m5 10v-4m5 4V9m5 8V4M3 20h18"/>
@endswitch</svg></span></div>
    <p class="erp-stat-value mt-1.5 text-2xl font-semibold tabular-nums {{ $emphasis ? 'text-indigo-700' : 'text-slate-900' }}">{{ $value }}</p>
    @if ($hint)
        <p class="erp-stat-hint mt-1 text-xs text-slate-500">{{ $hint }}</p>
    @endif
</div>
