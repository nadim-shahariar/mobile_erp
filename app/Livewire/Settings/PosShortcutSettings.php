<?php

declare(strict_types=1);

namespace App\Livewire\Settings;

use App\Models\Setting;
use App\Support\AuditLogger;
use App\Support\PosShortcuts;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/** Lets the owner choose the POS keyboard shortcuts (Settings → POS shortcuts). */
class PosShortcutSettings extends Component
{
    /** @var array<string, string> action => combo */
    public array $shortcuts = [];

    public function mount(): void
    {
        $this->authorize('settings.manage');
        $this->shortcuts = PosShortcuts::current();
    }

    public function save(): void
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();

        $clean = [];
        $owners = [];

        foreach (array_keys(PosShortcuts::ACTIONS) as $action) {
            $raw = (string) ($this->shortcuts[$action] ?? '');
            $combo = PosShortcuts::normalise($raw);

            if ($combo === null) {
                $this->addError("shortcuts.{$action}", "“{$raw}” is not a usable shortcut. Use F1–F12, or Ctrl / Alt with a letter or number.");

                continue;
            }

            if ($combo !== '' && in_array($combo, PosShortcuts::RESERVED, true)) {
                $this->addError("shortcuts.{$action}", "{$combo} is used by the browser. Choose another key.");

                continue;
            }

            if ($combo !== '' && isset($owners[$combo])) {
                $this->addError("shortcuts.{$action}", "{$combo} is already used for “".PosShortcuts::label($owners[$combo]).'”.');

                continue;
            }

            if ($combo !== '') {
                $owners[$combo] = $action;
            }

            $clean[$action] = $combo;
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $old = PosShortcuts::current();
        Setting::put(PosShortcuts::SETTING_KEY, $clean, 'pos', auth()->id());
        $this->shortcuts = $clean;

        AuditLogger::record('settings.pos_shortcuts_updated', null, $old, $clean, 'POS keyboard shortcuts changed', null, auth()->user());
        session()->flash('shortcutsSaved', 'POS shortcuts saved. They work the next time the POS page is opened or refreshed.');
    }

    public function resetDefaults(): void
    {
        $this->authorize('settings.manage');
        $this->resetErrorBag();
        $this->shortcuts = PosShortcuts::defaults();
    }

    public function render(): View
    {
        $groups = [];

        foreach (PosShortcuts::ACTIONS as $action => [$label, $group]) {
            $groups[$group][$action] = $label;
        }

        return view('livewire.settings.pos-shortcut-settings', ['groups' => $groups, 'defaults' => PosShortcuts::defaults()]);
    }
}
