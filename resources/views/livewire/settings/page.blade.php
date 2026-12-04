<div x-data="{ tab: ['shop','units','invoice','shortcuts','advanced'].includes(location.hash.slice(1)) ? location.hash.slice(1) : 'shop' }" class="mx-auto min-w-0 max-w-5xl space-y-4">
    <x-erp.page-header title="Settings" subtitle="Shop branding, cash memo design and business preferences. Changes are saved for this installation." />

    <nav class="grid grid-cols-2 gap-2 sm:grid-cols-5" aria-label="Settings sections">@foreach(['shop'=>'Shop details','units'=>'Units','invoice'=>'Cash memo','shortcuts'=>'POS shortcuts','advanced'=>'Advanced'] as $key=>$label)<button type="button" @click="tab='{{ $key }}'" :aria-pressed="tab==='{{ $key }}'" :class="tab==='{{ $key }}' ? 'bg-indigo-600 text-white' : 'bg-white text-slate-700'" class="rounded-lg border px-3 py-3 text-sm font-semibold">{{ $label }}</button>@endforeach</nav>
    @if($errors->any())<div role="alert" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-700">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
    <div x-show="tab==='units'" x-cloak><livewire:settings.unit-manager /></div>
    <div x-show="tab==='shortcuts'" x-cloak><livewire:settings.pos-shortcut-settings /></div>

    <form wire:submit="save" class="space-y-4">
<div x-show="tab==='advanced'" x-cloak>    <section class="mb-4 rounded-xl bg-white p-4 shadow"><h2 class="font-semibold">Optional purchasing features</h2><label class="mt-2 flex items-center gap-2"><input type="checkbox" wire:model="supplierAccounts"> Supplier purchase totals, paid / partial / due and due payment</label><label class="mt-2 flex items-center gap-2"><input type="checkbox" wire:model="purchaseLots"> Supplier lot orders, partial receipt and pending cancellations</label><p class="mt-2 text-sm text-slate-500">Use Save settings below to apply. Turning off a feature hides its tools; saved records are retained.</p></section>

</div>
        <x-erp.card x-show="tab==='units'" x-cloak title="Units and default workplace" description="New work starts in the default unit. You can switch units from the header when needed.">
            <label for="default-unit" class="text-sm font-semibold">Default unit</label>
            <select id="default-unit" wire:model="defaultUnitId" class="mt-1 w-full rounded-lg border-slate-300">
                @foreach($businessUnits->where('is_active', true) as $businessUnit)<option value="{{ $businessUnit->id }}">{{ $unitDetails[$businessUnit->id]['name'] ?? $businessUnit->name }}</option>@endforeach
            </select>
            @error('defaultUnitId')<p class="text-sm text-rose-600">{{ $message }}</p>@enderror
            <div class="mt-4 space-y-4">
                @foreach($businessUnits as $businessUnit)
                <div wire:key="settings-unit-{{ $businessUnit->id }}" class="rounded-lg border border-slate-200 p-3">
                    <p class="mb-2 text-xs text-slate-500">{{ $businessUnit->code }}{{ $businessUnit->is_active ? '' : ' · Inactive' }}</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="text-sm">Unit name<input wire:model="unitDetails.{{ $businessUnit->id }}.name" class="mt-1 w-full rounded-lg border-slate-300">@error('unitDetails.'.$businessUnit->id.'.name')<p class="text-rose-600">{{ $message }}</p>@enderror</label>
                        <label class="text-sm">Phone<input wire:model="unitDetails.{{ $businessUnit->id }}.phone" class="mt-1 w-full rounded-lg border-slate-300">@error('unitDetails.'.$businessUnit->id.'.phone')<p class="text-rose-600">{{ $message }}</p>@enderror</label>
                        <label class="text-sm sm:col-span-2">Address<input wire:model="unitDetails.{{ $businessUnit->id }}.address" class="mt-1 w-full rounded-lg border-slate-300">@error('unitDetails.'.$businessUnit->id.'.address')<p class="text-rose-600">{{ $message }}</p>@enderror</label>
                    </div>
                </div>
                @endforeach
            </div>
        </x-erp.card>
        <x-erp.card x-show="tab==='shop'" x-cloak title="Shop / renter identity" description="gi_gadget is the software provider. Enter the shop renting this installation; its identity appears throughout POS and customer invoices.">
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2">
                    <label for="settings-name" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Shop / renter name</label>
                    <input id="settings-name" type="text" wire:model="companyName" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    @error('companyName') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div class="sm:col-span-2">
                    <label for="settings-address" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Address</label>
                    <input id="settings-address" type="text" wire:model="companyAddress" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <label for="settings-phone" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Phone</label>
                    <input id="settings-phone" type="text" wire:model="companyPhone" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                </div>
                <div>
                    <label for="settings-email" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Email</label>
                    <input id="settings-email" type="email" wire:model="companyEmail" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    @error('companyEmail') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </x-erp.card>

        <x-erp.card x-show="tab==='invoice'" x-cloak title="Cash memo / invoice design" description="Customize this installation for any shop. Save changes, then open the preview.">
            <fieldset class="mb-6">
                <legend class="text-xs font-semibold text-slate-600">Memo layout</legend>
                <p class="mt-0.5 text-xs text-slate-500">Pick a design for every printed cash memo. “Preview” opens a sample with that layout; click Save to use it.</p>
                <div class="mt-3 grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
                    @foreach ($invoiceLayouts as $layoutKey => $layoutInfo)
                        <label wire:key="invoice-layout-{{ $layoutKey }}" class="erp-layout-option {{ $invoiceLayout === $layoutKey ? 'is-selected' : '' }}">
                            <input type="radio" wire:model.live="invoiceLayout" value="{{ $layoutKey }}" class="sr-only">
                            <span class="erp-layout-thumb erp-layout-thumb--{{ $layoutKey }}" style="--thumb-accent: {{ preg_match('/^#[0-9a-fA-F]{6}$/', $invoiceAccent) ? $invoiceAccent : '#008895' }}" aria-hidden="true"><i class="t-head"></i><i class="t-box"></i><i class="t-row"></i><i class="t-row"></i><i class="t-row"></i><i class="t-total"></i></span>
                            <span class="mt-2 flex items-center justify-between gap-2"><span class="text-sm font-semibold text-slate-800">{{ $layoutInfo['label'] }}</span>@if ($invoiceLayout === $layoutKey)<span class="rounded-full bg-indigo-600 px-2 py-0.5 text-[10px] font-bold text-white">Selected</span>@endif</span>
                            <span class="mt-1 block text-[11px] leading-snug text-slate-500">{{ $layoutInfo['description'] }}</span>
                            <a href="{{ route('invoices.preview', ['layout' => $layoutKey]) }}" target="_blank" rel="noopener" class="mt-2 inline-block text-xs font-semibold text-indigo-700 underline">Preview</a>
                        </label>
                    @endforeach
                </div>
                @error('invoiceLayout')<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
            </fieldset>
            <div class="grid gap-4 sm:grid-cols-2">
                <div class="sm:col-span-2"><label for="shop-logo" class="text-xs font-semibold text-slate-600">Shop logo (PNG, JPG or WebP, up to 2 MB)</label><input id="shop-logo" type="file" wire:model="logoUpload" accept="image/png,image/jpeg,image/webp" class="mt-1 block w-full text-sm">@error('logoUpload')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror
                    @if ($logoAvailable)<img src="{{ route('branding.logo', ['v' => substr(hash('sha256', (string) config('erp.company.logo_path')), 0, 12)]) }}" alt="Current shop logo" class="mt-3 max-h-20 max-w-48 object-contain"><label class="mt-2 flex gap-2 text-xs"><input type="checkbox" wire:model="removeLogo">Remove current logo</label>@endif
                </div>
                @foreach (['invoiceTitle' => 'Memo title', 'invoiceTagline' => 'Tagline / slogan', 'brandSubtitle' => 'Brand second line (optional)', 'termsHeading' => 'Warranty / terms heading', 'customerSignature' => 'Customer signature label', 'authorizedSignature' => 'Shop signature label'] as $field => $label)
                    <div><label for="setting-{{ $field }}" class="text-xs font-semibold text-slate-600">{{ $label }}</label><input id="setting-{{ $field }}" wire:model="{{ $field }}" type="text" class="mt-1 w-full rounded-lg border-slate-300 text-sm">@error($field)<p class="text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                @endforeach
                <div><label for="invoice-accent" class="text-xs font-semibold text-slate-600">Invoice accent colour</label><input id="invoice-accent" type="color" wire:model="invoiceAccent" class="mt-1 h-10 w-full rounded-lg border-slate-300">@error('invoiceAccent')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><label for="invoice-terms" class="text-xs font-semibold text-slate-600">Warranty, replacement and exchange terms</label><textarea id="invoice-terms" wire:model="invoiceTerms" rows="12" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></textarea><p class="mt-1 text-xs text-slate-500">One term per line. Use “Heading: details” for bold headings. {shop_name} is replaced with your business name.</p>@error('invoiceTerms')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                <div class="sm:col-span-2"><label for="invoice-footer" class="text-xs font-semibold text-slate-600">Invoice footer note</label><textarea id="invoice-footer" wire:model="invoiceFooter" rows="2" class="mt-1 w-full rounded-lg border-slate-300 text-sm"></textarea>@error('invoiceFooter')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror</div>
            </div>
            <a href="{{ route('invoices.preview') }}" target="_blank" rel="noopener" class="mt-4 inline-block rounded-lg border border-indigo-300 px-3 py-2 text-sm font-semibold text-indigo-700">Preview saved cash memo</a>
        </x-erp.card>

        <x-erp.card x-show="tab==='shop'" x-cloak title="Locale and money">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="settings-timezone" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Business timezone</label>
                    <select id="settings-timezone" wire:model="timezone" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @foreach ($timezones as $zone)
                            <option value="{{ $zone }}">{{ $zone }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[11px] text-slate-500">Timestamps are stored in UTC; business-day boundaries use this zone.</p>
                    @error('timezone') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
                <div><label for="currency-code" class="text-xs font-semibold text-slate-600">Currency code</label><input id="currency-code" wire:model="currencyCode" maxlength="3" placeholder="BDT / USD / INR" class="mt-1 w-full rounded-lg border-slate-300 text-sm">@error('currencyCode')<p class="text-xs text-rose-600">{{ $message }}</p>@enderror</div>
                <div>
                    <label for="settings-currency" class="text-xs font-semibold uppercase tracking-wide text-slate-600">Currency symbol</label>
                    <input id="settings-currency" type="text" wire:model="currencySymbol" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    @error('currencySymbol') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                </div>
            </div>
        </x-erp.card>

        <x-erp.card x-show="tab==='advanced'" x-cloak title="Policy defaults">
            <div class="space-y-3">
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" wire:model="requireImeiLuhn" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Require valid 15-digit IMEIs (Luhn). Turning this off makes every IMEI "legacy/unverified" unless explicitly overridden — not recommended.</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" wire:model="allowNegativeAccessoryStock" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Allow negative accessory stock (back-order). Off by default: stock cannot go below zero.</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" wire:model="guestExpenseRequiresName" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Require a guest name for hospitality expenses (applies to the expense module).</span>
                </label>
                <label class="flex items-start gap-2 text-sm text-slate-700">
                    <input type="checkbox" wire:model="lowStockAlerts" class="mt-0.5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                    <span>Show low-stock accessory alerts on the control center.</span>
                </label>
            </div>
        </x-erp.card>

        <div x-show="tab!=='shortcuts'" class="sticky bottom-0 flex justify-end rounded-lg border bg-white p-3 shadow-sm">
            <button type="submit" class="w-full sm:w-auto rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Save settings</button>
        </div>
    </form>

    <x-erp.card x-show="tab==='advanced'" x-cloak class="mt-5" title="Build information">
        <dl class="grid gap-2 text-sm sm:grid-cols-2">
            <div><dt class="text-xs uppercase tracking-wide text-slate-500">Application</dt><dd class="text-slate-800">{{ config('erp.product.name','gi_gadget') }} · Shop management</dd></div>
            <div><dt class="text-xs uppercase tracking-wide text-slate-500">Laravel</dt><dd class="text-slate-800">{{ app()->version() }}</dd></div>
            <div><dt class="text-xs uppercase tracking-wide text-slate-500">PHP</dt><dd class="text-slate-800">{{ PHP_VERSION }}</dd></div>
            <div><dt class="text-xs uppercase tracking-wide text-slate-500">Storage timezone</dt><dd class="text-slate-800">UTC (business: {{ config('erp.timezone') }})</dd></div>
        </dl>
    </x-erp.card>
</div>
