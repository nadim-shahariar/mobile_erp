<?php

declare(strict_types=1);

namespace App\Livewire\Reports;

use App\Domain\Reporting\ReportService;
use App\Models\BusinessUnit;
use App\Support\BusinessClock;
use App\Support\UnitContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

#[Layout('layouts.app')]
class ReportIndex extends Component
{
    #[Url]
    public string $report = 'overview';

    #[Url]
    public string $period = 'month';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    #[Url]
    public string $unit = 'all';

    #[Url]
    public string $group = 'day';

    public function mount(): void
    {
        $this->authorize('reports.sales');
        $this->unit = request()->has('unit') ? $this->unit : (string) app(UnitContext::class)->requireCurrent(auth()->user())->id;
        $this->syncPeriod();
    }

    public function updatedPeriod(): void
    {
        $this->syncPeriod();
    }

    public function updatedFrom(): void
    {
        $this->period = 'custom';
    }

    public function updatedTo(): void
    {
        $this->period = 'custom';
    }

    public function render(ReportService $reports)
    {
        $this->authorize('reports.sales');

        $this->validate([
            'report' => 'required|in:overview,sales,purchases,dues,expenses,collections,supplier_payments,stock',
            'period' => 'required|in:today,week,month,last_month,year,custom',
            'group' => 'required|in:day,month,year',
            'from' => $this->period === 'custom' ? 'required|date_format:Y-m-d' : 'nullable|date_format:Y-m-d',
            'to' => $this->period === 'custom' ? 'required|date_format:Y-m-d|after_or_equal:from' : 'nullable|date_format:Y-m-d',
            'unit' => 'required|string|max:24',
        ]);

        $scope = $reports->scope(auth()->user(), $this->unit);
        $range = $reports->range($this->period, $this->from, $this->to);
        $summary = $reports->summary($scope, $range);
        $sales = $reports->sales($scope, $range);
        $purchases = $reports->purchases($scope, $range);
        $expenses = $reports->expenses($scope, $range);
        $collections = $reports->collections($scope, $range);

        return view('livewire.reports.index', [
            'sales' => $sales,
            'purchases' => $purchases,
            'dues' => $reports->dues($scope, $range),
            'expenses' => $expenses,
            'collections' => $collections,
            'supplierPayments' => $reports->supplierPayments($scope, $range),
            'stock' => $reports->stock($scope),
            'grouped' => $reports->grouped($sales, $purchases, $expenses, $collections, $this->group),
            'summary' => $summary,
            'range' => $range,
            'units' => BusinessUnit::query()->whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get(),
            'company' => config('erp.company'),
            'currency' => config('erp.currency.symbol'),
            'canSeeCost' => auth()->user()->can('reports.cost_profit'),
        ]);
    }

    private function syncPeriod(): void
    {
        $today = BusinessClock::today();

        [$this->from, $this->to] = match ($this->period) {
            'today' => [$today->toDateString(), $today->toDateString()],
            'week' => [$today->startOfWeek()->toDateString(), $today->toDateString()],
            'year' => [$today->startOfYear()->toDateString(), $today->toDateString()],
            'last_month' => [$today->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->subMonthNoOverflow()->endOfMonth()->toDateString()],
            'custom' => [$this->from, $this->to],
            default => [$today->startOfMonth()->toDateString(), $today->toDateString()],
        };
    }
}
