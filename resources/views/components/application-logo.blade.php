<div {{ $attributes->merge(['class' => 'flex items-center gap-2']) }}>
    <x-erp.shop-mark />
    <span class="text-base font-semibold tracking-tight text-slate-800">{{ config('erp.company.name') }}</span>
</div>
