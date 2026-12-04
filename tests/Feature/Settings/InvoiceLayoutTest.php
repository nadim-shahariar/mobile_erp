<?php

declare(strict_types=1);

namespace Tests\Feature\Settings;

use App\Livewire\Settings\SettingsPage;
use App\Models\Setting;
use App\Support\InvoiceLayouts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class InvoiceLayoutTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
        Setting::flushMemo();
    }

    public function test_settings_offers_five_layouts_and_saves_the_choice(): void
    {
        $this->assertCount(5, InvoiceLayouts::OPTIONS);
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $page = Livewire::actingAs($owner)->test(SettingsPage::class)->assertSet('invoiceLayout', 'classic');
        foreach (InvoiceLayouts::OPTIONS as $info) {
            $page->assertSee($info['label']);
        }
        $page->set('invoiceLayout', 'receipt')->call('save')->assertHasNoErrors();
        $this->assertSame('receipt', Setting::get('invoice.layout'));

        $this->actingAs($owner)->get(route('invoices.preview'))->assertOk()->assertSee('class="layout-receipt"', false);
        $this->actingAs($owner)->get(route('invoices.preview', ['layout' => 'bold']))->assertOk()->assertSee('class="layout-bold"', false);
        $this->actingAs($owner)->get(route('invoices.preview', ['layout' => 'nope']))->assertOk()->assertSee('class="layout-receipt"', false);
    }

    public function test_unknown_layout_is_rejected(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        Livewire::actingAs($owner)->test(SettingsPage::class)->set('invoiceLayout', 'fancy')->call('save')->assertHasErrors('invoiceLayout');
        $this->assertNull(Setting::get('invoice.layout'));
    }
}
