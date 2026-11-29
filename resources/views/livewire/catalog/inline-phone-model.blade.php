<div class="min-w-64 space-y-2" x-data="{ adding: @entangle($path.'.new_model') }">
    <div x-show="!adding"><select wire:model="{{ $path }}.product_variant_id" class="w-full rounded-lg border-slate-300 text-sm"><option value="">Select existing model / variant</option>@foreach($phoneVariants as $variant)<option value="{{ $variant->id }}">{{ $variant->displayName() }}</option>@endforeach</select></div>
    @can('catalog.manage')<label class="flex items-center gap-2 text-xs font-semibold text-indigo-700"><input type="checkbox" x-model="adding" class="rounded border-slate-300">Type model / add a new variant</label>@endcan
    <div x-cloak x-show="adding" class="space-y-2 rounded-lg border border-indigo-100 bg-indigo-50 p-2">
        <div class="grid grid-cols-2 gap-2"><label class="text-xs">Brand<input wire:model="{{ $path }}.brand_name" list="inline-brands" placeholder="Apple / Samsung…" class="mt-1 w-full rounded border-slate-300 text-xs"></label><label class="text-xs">Model name<input wire:model="{{ $path }}.model_name" list="inline-models" placeholder="Type existing or new model" class="mt-1 w-full rounded border-slate-300 text-xs"></label></div>
        <div class="grid grid-cols-2 gap-2">@foreach(['storage'=>'Storage','ram'=>'RAM','color'=>'Colour','country'=>'Country variant'] as $modelField=>$modelLabel)<label class="text-xs">{{ $modelLabel }}<input wire:model="{{ $path }}.{{ $modelField }}" class="mt-1 w-full rounded border-slate-300 text-xs"></label>@endforeach</div>
        <p class="text-xs text-indigo-700">Save this form normally. A new model / variant is added automatically; existing ones are reused.</p>
    </div>
</div>
