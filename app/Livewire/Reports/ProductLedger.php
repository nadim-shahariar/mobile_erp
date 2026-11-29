<?php

namespace App\Livewire\Reports;

use App\Domain\Reporting\ProductLedgerQuery;
use App\Models\BusinessUnit;
use App\Models\ProductVariant;
use App\Models\Sale;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\UnitContext;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class ProductLedger extends Component
{
    use WithPagination;

    #[Url]
    public string $status = 'ALL';

    #[Url]
    public string $type = 'ALL';

    #[Url]
    public string $search = '';

    #[Url]
    public string $unit = 'all';

    #[Url]
    public string $period = 'all';

    #[Url]
    public string $from = '';

    #[Url]
    public string $to = '';

    public function mount(): void
    {
        $this->authorize('reports.cost_profit');
        $this->unit = request()->has('unit') ? $this->unit : (string) app(UnitContext::class)->requireCurrent(auth()->user())->id;
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    public function updatedFrom(): void
    {
        $this->period = 'custom';
        $this->resetPage();
    }

    public function updatedTo(): void
    {
        $this->period = 'custom';
        $this->resetPage();
    }

    public function updatedPeriod(): void
    {
        $today = BusinessClock::today();
        $this->from = match ($this->period) {
            'today' => $today->toDateString(),'7days' => $today->subDays(6)->toDateString(),'month' => $today->startOfMonth()->toDateString(),default => ''
        };
        $this->to = $this->from !== '' ? $today->toDateString() : '';
        $this->resetPage();
    }

    public function render()
    {
        $this->authorize('reports.cost_profit');
        $this->authorize('inventory.cost.view');
        $this->validate(['search' => 'nullable|string|max:180', 'unit' => 'required|string|max:24', 'period' => 'in:all,today,7days,month,custom', 'status' => 'in:ALL,SOLD,IN_STOCK,IN_REPAIR', 'type' => 'in:ALL,PHONE,ACCESSORY', 'from' => 'nullable|date_format:Y-m-d', 'to' => $this->from !== '' ? 'nullable|date_format:Y-m-d|after_or_equal:from' : 'nullable|date_format:Y-m-d']);
        $rows = app(ProductLedgerQuery::class)->query(auth()->user(), $this->only('status', 'type', 'search', 'unit', 'from', 'to'))->orderByDesc('date_at')->orderBy('kind')->orderByDesc('row_id')->paginate(50);
        $sales = Sale::with('items')->whereIn('id', $rows->pluck('sale_id')->filter()->unique())->get()->keyBy('id');
        $net = [];
        foreach ($sales as $sale) {
            $denominator = Money::of($sale->subtotal)->toMinorUnits();
            $remaining = Money::of($sale->invoice_discount_total)->toMinorUnits();
            $allocations = [];
            $remainders = [];
            foreach ($sale->items->sortBy('id') as $item) {
                $base = Money::of($item->line_total)->toMinorUnits();
                $numerator = bcmul((string) $base, (string) Money::of($sale->invoice_discount_total)->toMinorUnits(), 0);
                $share = $denominator > 0 ? (int) bcdiv($numerator, (string) $denominator, 0) : 0;
                $allocations[$item->id] = $share;
                $remaining -= $share;
                $remainders[] = ['id' => $item->id, 'base' => $base, 'remainder' => $denominator > 0 ? bcmod($numerator, (string) $denominator) : '0'];
            }
            usort($remainders, fn ($a, $b) => bccomp($b['remainder'], $a['remainder']) ?: $a['id'] <=> $b['id']);
            foreach ($remainders as $part) {
                if ($remaining > 0 && $allocations[$part['id']] < $part['base']) {
                    $allocations[$part['id']]++;
                    $remaining--;
                }
            }
            foreach ($sale->items as $item) {
                $net[$item->id] = Money::of($item->line_total)->sub(Money::fromMinorUnits($allocations[$item->id]));
            }
        }

        $cost = Money::zero();
        $revenue = Money::zero();
        $profit = Money::zero();
        foreach ($rows as $row) {
            $row->cost = Money::of($row->cost_total);
            $cost = $cost->add($row->cost);
            $row->sold = $row->sale_id ? ($net[$row->row_id] ?? Money::zero()) : null;
            $row->profit = $row->sold?->sub($row->cost);
            if ($row->sold) {
                $revenue = $revenue->add($row->sold);
                $profit = $profit->add($row->profit);
            }
        }

        return view('livewire.reports.product-ledger', ['rows' => $rows, 'variants' => ProductVariant::with('product.brand')->whereIn('id', $rows->pluck('variant_id')->unique())->get()->keyBy('id'), 'sales' => $sales, 'pageCost' => $cost, 'pageRevenue' => $revenue, 'pageProfit' => $profit, 'units' => BusinessUnit::whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get()]);
    }
}
