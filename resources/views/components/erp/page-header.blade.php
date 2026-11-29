@props(['title', 'subtitle' => null])
<div class="erp-page-header mb-5 flex flex-wrap items-end justify-between gap-3">
    <div>
        <h1 class="erp-page-title text-xl font-semibold tracking-tight text-slate-900">{{ $title }}</h1>
        @if ($subtitle)
            <p class="erp-page-subtitle mt-1 max-w-3xl text-sm text-slate-500">{{ $subtitle }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="flex flex-wrap items-center gap-2">{{ $actions }}</div>
    @endisset
</div>
