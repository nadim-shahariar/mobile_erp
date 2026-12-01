<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Domain\Sales\SaleService;
use App\Livewire\Reports\ReportIndex;
use App\Models\Sale;
use App\Support\UnitContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Concerns\BuildsErpScenario;
use Tests\TestCase;

class ReportIndexTest extends TestCase
{
    use BuildsErpScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootErp();
    }

    public function test_reports_show_real_sales_and_support_day_month_year_grouping(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2401), '50000');
        $sale = app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '60000']],
            'payments' => [['method' => 'CASH', 'amount' => '60000']],
        ], $owner);

        $component = Livewire::actingAs($owner)->test(ReportIndex::class)
            ->assertSee('Reports')
            ->assertSee('Print / PDF')
            ->assertSee('60,000.00');

        foreach (['day', 'month', 'year'] as $group) {
            $component->set('group', $group)->assertHasNoErrors();
        }

        $component->set('report', 'sales')->assertSee($sale->invoice_no);
        $component->set('period', 'today')->assertHasNoErrors()->assertSee($sale->invoice_no);
    }

    public function test_reports_are_scoped_and_require_permission(): void
    {
        $owner = $this->staff('owner', [$this->unitOne->id]);
        $cashier = $this->staff('cashier', [$this->unitOne->id]);
        $this->actingAs($owner);
        app(UnitContext::class)->set($owner, $this->unitOne);
        $phone = $this->addPhoneToStock($owner, $this->unitOne, $this->phoneVariant(), $this->validImei(2402), '50000');
        app(SaleService::class)->post([
            'business_unit_id' => $this->unitOne->id,
            'items' => [['line_type' => 'PHONE', 'serialized_unit_id' => $phone->id, 'unit_price' => '61000']],
            'payments' => [['method' => 'CASH', 'amount' => '61000']],
        ], $owner);

        $this->assertSame(1, Sale::count());
        Livewire::actingAs($cashier)->test(ReportIndex::class)->assertForbidden();
    }
}
