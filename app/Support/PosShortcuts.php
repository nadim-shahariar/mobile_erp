<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Setting;

/**
 * Keyboard shortcuts for the POS counter. The shop owner can change them in
 * Settings; the POS page reads the merged map and triggers the matching
 * button (so permissions and disabled states still apply).
 *
 * Combos are stored in a normalised form: modifiers in the order
 * Ctrl, Alt, Shift, Meta, then one key, joined with "+" (e.g. "Alt+N", "F9").
 */
final class PosShortcuts
{
    public const SETTING_KEY = 'pos.shortcuts';

    /** action => [label, group, default combo] */
    public const ACTIONS = [
        'search' => ['Focus scan / search box', 'Selling', 'F2'],
        'customer' => ['Choose customer', 'Selling', 'F3'],
        'add_customer' => ['Add new customer', 'Selling', 'F4'],
        'invoice_discount' => ['Invoice discount', 'Payment', 'F6'],
        'exact_cash' => ['Exact cash payment', 'Payment', 'F7'],
        'exact_bank' => ['Exact bank payment', 'Payment', 'Alt+B'],
        'exact_bkash' => ['Exact bKash payment', 'Payment', 'Alt+K'],
        'split_payment' => ['Add split payment', 'Payment', 'F8'],
        'post_sale' => ['Post sale', 'Payment', 'F9'],
        'notes' => ['Invoice note', 'Payment', 'Alt+O'],
        'new_phone' => ['Add new phone to stock', 'Stock', 'Alt+P'],
        'new_accessory' => ['Add new accessory to stock', 'Stock', 'Alt+A'],
        'exchange' => ['Exchange product', 'Stock', 'Alt+X'],
        'handoff' => ['Send / return / transfer scanned phone', 'Stock', 'Alt+H'],
        'transfer' => ['Transfer to another unit', 'Stock', 'Alt+M'],
        'repair' => ['Send scanned phone to repair', 'Stock', 'Alt+R'],
        'labels' => ['Barcode / sticker labels', 'Stock', 'Alt+L'],
        'expense' => ['Expense / salary', 'Counter', 'Alt+E'],
        'tools' => ['Counter tools menu', 'Counter', 'Alt+T'],
        'help' => ['Show shortcut list', 'Counter', 'F1'],
    ];

    /** Browser / OS keys that cannot (or must not) be taken over by a web page. */
    public const RESERVED = [
        'F5', 'F11', 'F12', 'Ctrl+R', 'Ctrl+Shift+R', 'Ctrl+W', 'Ctrl+T', 'Ctrl+N', 'Ctrl+Shift+N', 'Ctrl+Shift+T',
        'Ctrl+Tab', 'Ctrl+Shift+Tab', 'Ctrl+L', 'Ctrl+P', 'Ctrl+C', 'Ctrl+V', 'Ctrl+X', 'Ctrl+A', 'Ctrl+Z',
        'Alt+F4', 'Alt+Tab', 'Meta+Q', 'Meta+W', 'Meta+R', 'Meta+T', 'Meta+N', 'Meta+L', 'Meta+C', 'Meta+V',
        'Meta+X', 'Meta+A', 'Meta+Z', 'Meta+Tab', 'Escape', 'Enter', 'Tab', 'Backspace', 'Delete', 'Space',
    ];

    private const MODIFIERS = ['Ctrl', 'Alt', 'Shift', 'Meta'];

    /** @return array<string, string> action => combo ('' = disabled) */
    public static function defaults(): array
    {
        return array_map(fn (array $action) => $action[2], self::ACTIONS);
    }

    /** @return array<string, string> action => combo ('' = disabled) */
    public static function current(): array
    {
        $saved = Setting::get(self::SETTING_KEY, []);
        $map = self::defaults();

        foreach (is_array($saved) ? $saved : [] as $action => $combo) {
            if (array_key_exists($action, $map) && is_string($combo)) {
                $map[$action] = self::normalise($combo) ?? '';
            }
        }

        return $map;
    }

    /** Canonical form of a combo, or null when it is not a valid single shortcut. */
    public static function normalise(string $combo): ?string
    {
        $combo = trim($combo);

        if ($combo === '') {
            return '';
        }

        $parts = array_values(array_filter(array_map('trim', explode('+', $combo)), fn ($part) => $part !== ''));
        $modifiers = [];
        $key = null;

        foreach ($parts as $part) {
            $modifier = match (strtolower($part)) {
                'ctrl', 'control' => 'Ctrl',
                'alt', 'option' => 'Alt',
                'shift' => 'Shift',
                'meta', 'cmd', 'command', 'win' => 'Meta',
                default => null,
            };

            if ($modifier !== null) {
                $modifiers[$modifier] = true;

                continue;
            }

            if ($key !== null) {
                return null;
            }

            $key = self::normaliseKey($part);

            if ($key === null) {
                return null;
            }
        }

        if ($key === null) {
            return null;
        }

        $ordered = array_values(array_filter(self::MODIFIERS, fn ($modifier) => isset($modifiers[$modifier])));
        $isFunctionKey = (bool) preg_match('/^F([1-9]|1[0-2])$/', $key);

        // A plain letter/digit would fire while the cashier types an IMEI.
        if (! $isFunctionKey && array_diff($ordered, ['Shift']) === []) {
            return null;
        }

        return implode('+', [...$ordered, $key]);
    }

    public static function label(string $action): string
    {
        return self::ACTIONS[$action][0] ?? $action;
    }

    private static function normaliseKey(string $key): ?string
    {
        if (preg_match('/^f([1-9]|1[0-2])$/i', $key)) {
            return strtoupper($key);
        }

        if (preg_match('/^[a-z0-9]$/i', $key)) {
            return strtoupper($key);
        }

        $named = [
            'escape' => 'Escape', 'esc' => 'Escape', 'enter' => 'Enter', 'tab' => 'Tab', 'space' => 'Space',
            'backspace' => 'Backspace', 'delete' => 'Delete', 'home' => 'Home', 'end' => 'End',
            'pageup' => 'PageUp', 'pagedown' => 'PageDown', 'insert' => 'Insert',
            'arrowup' => 'ArrowUp', 'arrowdown' => 'ArrowDown', 'arrowleft' => 'ArrowLeft', 'arrowright' => 'ArrowRight',
            '/' => '/', '.' => '.', ',' => ',', ';' => ';', '=' => '=', '-' => '-', '[' => '[', ']' => ']',
        ];

        return $named[strtolower($key)] ?? null;
    }
}
