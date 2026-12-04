import './bootstrap';
import { comboFromEvent, registerPosShortcuts } from './pos-shortcuts';

window.posShortcutFromEvent = comboFromEvent;

// Livewire loads and starts Alpine for app and POS pages.
// Register before Livewire starts Alpine; fall back if Alpine is already loaded.
if (window.Alpine) registerPosShortcuts(window.Alpine);
else document.addEventListener('alpine:init', () => registerPosShortcuts(window.Alpine));
