<div class="space-y-4">
    <x-erp.card title="POS keyboard shortcuts" description="Click a box, then press the keys you want (for example F9 or Alt + N). Backspace clears a shortcut, Esc cancels.">
        <x-slot:actions>
            <button type="button" wire:click="resetDefaults" class="rounded-lg border border-slate-300 px-3 py-2 text-xs font-semibold text-slate-700 hover:bg-slate-50">Reset to defaults</button>
        </x-slot:actions>

        @if (session('shortcutsSaved'))
            <p role="status" class="mb-4 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ session('shortcutsSaved') }}</p>
        @endif

        <div class="grid gap-5 lg:grid-cols-2">
            @foreach ($groups as $group => $actions)
                <section class="erp-shortcut-group" aria-label="{{ $group }} shortcuts">
                    <h3 class="erp-shortcut-group-title">{{ $group }}</h3>
                    <ul class="divide-y divide-slate-100">
                        @foreach ($actions as $action => $label)
                            <li wire:key="shortcut-{{ $action }}" class="py-2.5" x-data="shortcutCapture('shortcuts.{{ $action }}')">
                                <div class="flex items-center gap-3">
                                    <span class="min-w-0 flex-1 text-sm text-slate-700">{{ $label }}</span>
                                    <button type="button"
                                        id="shortcut-{{ $action }}"
                                        @click="start()" @focus="start()" @blur="stop()" @keydown="capture($event)"
                                        :class="recording ? 'erp-key-capture is-recording' : 'erp-key-capture'"
                                        aria-label="Shortcut for {{ $label }}. Press to change.">
                                        <span x-show="recording" x-cloak>Press keys…</span>
                                        <span x-show="!recording">
                                            @if (filled($shortcuts[$action] ?? ''))
                                                @foreach (explode('+', $shortcuts[$action]) as $keyPart)<kbd class="erp-kbd">{{ $keyPart }}</kbd>@endforeach
                                            @else
                                                <span class="text-xs text-slate-400">Off</span>
                                            @endif
                                        </span>
                                    </button>
                                    <button type="button" wire:click="$set('shortcuts.{{ $action }}', '')" class="rounded-md px-1.5 py-1 text-xs text-slate-400 hover:bg-slate-100 hover:text-rose-600" title="Turn off" aria-label="Turn off shortcut for {{ $label }}">✕</button>
                                </div>
                                @if (($shortcuts[$action] ?? '') !== ($defaults[$action] ?? ''))
                                    <p class="mt-1 text-[11px] text-slate-400">Default: {{ $defaults[$action] ?: 'off' }}</p>
                                @endif
                                @error("shortcuts.{$action}")<p class="mt-1 text-xs text-rose-600">{{ $message }}</p>@enderror
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>

        <div class="mt-5 flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-4">
            <p class="text-xs text-slate-500">Plain letters are not allowed (they would fire while scanning an IMEI). Browser keys such as F5, Ctrl+W or Ctrl+P are blocked.</p>
            <button type="button" wire:click="save" wire:loading.attr="disabled" class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Save shortcuts</button>
        </div>
    </x-erp.card>
</div>
