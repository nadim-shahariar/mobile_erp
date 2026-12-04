<?php

declare(strict_types=1);

namespace App\Support;

/** Printable cash memo designs a shop can choose in Settings → Cash memo. */
final class InvoiceLayouts
{
    public const SETTING_KEY = 'invoice.layout';

    public const DEFAULT = 'classic';

    /** @var array<string, array{label: string, description: string}> */
    public const OPTIONS = [
        'classic' => ['label' => 'Classic', 'description' => 'Accent line under the header, dark table heading. The original A4 memo.'],
        'modern' => ['label' => 'Modern', 'description' => 'Coloured header band, rounded boxes and a highlighted total.'],
        'minimal' => ['label' => 'Minimal', 'description' => 'Clean black-and-white with thin lines. Saves printer ink.'],
        'bold' => ['label' => 'Bold', 'description' => 'Dark header block, large title and a dark totals box.'],
        'receipt' => ['label' => 'POS receipt (80 mm)', 'description' => 'Narrow layout for thermal receipt printers.'],
    ];

    public static function resolve(?string $layout): string
    {
        return is_string($layout) && array_key_exists($layout, self::OPTIONS) ? $layout : self::DEFAULT;
    }

    public static function current(): string
    {
        return self::resolve((string) config('erp.invoice.layout', self::DEFAULT));
    }
}
