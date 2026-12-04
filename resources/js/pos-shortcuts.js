// Keyboard shortcuts for the POS counter. Combos use the same canonical form as
// App\Support\PosShortcuts: Ctrl, Alt, Shift, Meta, then one key ("Alt+N", "F9").

const MODIFIER_KEYS = ['Control', 'Alt', 'Shift', 'Meta', 'AltGraph', 'CapsLock'];

const NAMED_KEYS = {
    Escape: 'Escape', Enter: 'Enter', Tab: 'Tab', ' ': 'Space', Backspace: 'Backspace', Delete: 'Delete',
    Home: 'Home', End: 'End', PageUp: 'PageUp', PageDown: 'PageDown', Insert: 'Insert',
    ArrowUp: 'ArrowUp', ArrowDown: 'ArrowDown', ArrowLeft: 'ArrowLeft', ArrowRight: 'ArrowRight',
};

/** Canonical combo for a keydown event, or null for a lone modifier key. */
export function comboFromEvent(event) {
    if (MODIFIER_KEYS.includes(event.key)) return null;

    let key = null;
    // Use the physical key for letters/digits so Alt/Option on macOS still gives "A", not "å".
    const code = event.code || '';
    if (/^Key[A-Z]$/.test(code)) key = code.slice(3);
    else if (/^Digit[0-9]$/.test(code)) key = code.slice(5);
    else if (/^Numpad[0-9]$/.test(code)) key = code.slice(6);
    else if (/^F([1-9]|1[0-2])$/.test(event.key)) key = event.key;
    else if (NAMED_KEYS[event.key]) key = NAMED_KEYS[event.key];
    else if (event.key && event.key.length === 1) key = event.key.toUpperCase();
    if (!key) return null;

    const parts = [];
    if (event.ctrlKey) parts.push('Ctrl');
    if (event.altKey) parts.push('Alt');
    if (event.shiftKey) parts.push('Shift');
    if (event.metaKey) parts.push('Meta');
    parts.push(key);

    return parts.join('+');
}

function isTyping(target) {
    if (!target) return false;
    if (target.isContentEditable) return true;
    const tag = target.tagName;
    return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT';
}

function isVisible(element) {
    return !!(element && (element.offsetWidth || element.offsetHeight || element.getClientRects().length));
}

export function registerPosShortcuts(Alpine) {
    if (!Alpine) return;

    // Settings → POS shortcuts: a field that records the next key combination.
    Alpine.data('shortcutCapture', (model) => ({
        recording: false,
        start() { this.recording = true; },
        stop() { this.recording = false; },
        capture(event) {
            if (!this.recording) return;
            if (event.key === 'Tab') return; // keep keyboard navigation working
            event.preventDefault();
            event.stopPropagation();
            if (event.key === 'Escape') { this.recording = false; return; }
            if ((event.key === 'Backspace' || event.key === 'Delete') && !event.ctrlKey && !event.altKey && !event.metaKey) {
                this.$wire.set(model, '');
                this.recording = false;
                return;
            }
            const combo = comboFromEvent(event);
            if (!combo) return;
            this.$wire.set(model, combo);
            this.recording = false;
        },
    }));

    // POS page: run the action whose button/field carries data-pos-action.
    Alpine.data('posShortcuts', (map) => ({
        map,
        helpOpen: false,
        get byCombo() {
            const lookup = {};
            Object.entries(this.map || {}).forEach(([action, combo]) => { if (combo) lookup[combo] = action; });
            return lookup;
        },
        comboFor(action) { return (this.map || {})[action] || ''; },
        handle(event) {
            if (event.defaultPrevented || event.isComposing) return;
            const combo = comboFromEvent(event);
            if (!combo) return;
            const action = this.byCombo[combo];
            if (!action) return;

            // While typing, plain function keys and modifier combos still work, but
            // never steal keys from another open dialog (stock entry, exchange, etc.).
            const dialog = document.querySelector('[role="dialog"][aria-modal="true"]');
            if (dialog && !dialog.contains(this.$root) && action !== 'help') return;
            if (isTyping(event.target) && !/^(F\d+|.*(Ctrl|Alt|Meta)\+)/.test(combo)) return;

            event.preventDefault();
            this.run(action);
        },
        run(action) {
            if (action === 'help') { this.helpOpen = !this.helpOpen; return; }
            this.helpOpen = false;

            const targets = Array.from(document.querySelectorAll(`[data-pos-action="${action}"]`));
            const target = targets.find(isVisible) || targets[0];
            if (!target) { this.flash(`“${action.replace(/_/g, ' ')}” is not available here.`); return; }
            if (target.disabled || target.getAttribute('aria-disabled') === 'true') { this.flash(target.dataset.posDisabledHint || 'This action is not available right now.'); return; }

            if (target.tagName === 'DETAILS') {
                target.open = !target.open;
                if (target.open) target.querySelector('button, a, input, select')?.focus();
                target.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
                return;
            }
            if (['INPUT', 'SELECT', 'TEXTAREA'].includes(target.tagName)) {
                target.scrollIntoView({ block: 'center', behavior: 'smooth' });
                target.focus();
                if (target.select && target.tagName !== 'SELECT') target.select();
                if (target.tagName === 'SELECT' && typeof target.showPicker === 'function') {
                    try { target.showPicker(); } catch (error) { /* not allowed without a gesture in some browsers */ }
                }
                return;
            }
            target.click();
        },
        toast: '',
        flash(message) {
            this.toast = message;
            clearTimeout(this._toastTimer);
            this._toastTimer = setTimeout(() => { this.toast = ''; }, 2200);
        },
    }));
}
