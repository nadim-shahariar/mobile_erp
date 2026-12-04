<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Livewire\Pos\PosTerminal;
use App\Livewire\Settings\PosShortcutSettings;
use App\Models\Setting;
use App\Support\PosShortcuts;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class PosShortcutSettingsTest extends TestCase
{
    use BuildsErpScenario, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_combos_are_normalised_and_unsafe_ones_rejected(): void
    {
        $this->assertSame('Ctrl+Alt+N', PosShortcuts::normalise('alt + ctrl + n'));
        $this->assertSame('F9', PosShortcuts::normalise('f9'));
        $this->assertSame('Shift+F2', PosShortcuts::normalise('Shift+F2'));
        $this->assertSame('', PosShortcuts::normalise(''));
        $this->assertNull(PosShortcuts::normalise('N'), 'a plain letter would fire while scanning');
        $this->assertNull(PosShortcuts::normalise('Shift+N'));
        $this->assertNull(PosShortcuts::normalise('Alt+N+M'));
    }

    public function test_owner_saves_shortcuts_and_pos_uses_them(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);

        Livewire::actingAs($owner)->test(PosShortcutSettings::class)
            ->set('shortcuts.post_sale', 'ctrl+enter')
            ->set('shortcuts.labels', '')
            ->call('save')
            ->assertHasNoErrors();

        Setting::flushMemo();
        $this->assertSame('Ctrl+Enter', PosShortcuts::current()['post_sale']);
        $this->assertSame('', PosShortcuts::current()['labels']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'settings.pos_shortcuts_updated']);

        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitOne);
        Livewire::test(PosTerminal::class)
            ->assertSee('data-pos-action="post_sale"', false)
            ->assertSee('\\u0022post_sale\\u0022:\\u0022Ctrl+Enter\\u0022', false);
    }

    public function test_duplicate_reserved_and_invalid_shortcuts_are_refused(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);

        Livewire::actingAs($owner)->test(PosShortcutSettings::class)
            ->set('shortcuts.post_sale', 'F2')
            ->set('shortcuts.notes', 'Ctrl+W')
            ->set('shortcuts.labels', 'L')
            ->call('save')
            ->assertHasErrors(['shortcuts.post_sale', 'shortcuts.notes', 'shortcuts.labels']);

        Setting::flushMemo();
        $this->assertSame(PosShortcuts::defaults(), PosShortcuts::current());
    }

    public function test_cashier_cannot_change_shortcuts(): void
    {
        $cashier = $this->staff('cashier', [$this->unitOne->id]);

        Livewire::actingAs($cashier)->test(PosShortcutSettings::class)->assertForbidden();
    }
}
