<?php

namespace App\Livewire\Settings;

use App\Models\AccessoryStockBalance;
use App\Models\BusinessUnit;
use App\Models\ExternalDelivery;
use App\Models\PhoneRepair;
use App\Models\Purchase;
use App\Models\PurchaseLot;
use App\Models\SalaryMonth;
use App\Models\Sale;
use App\Models\SerializedUnit;
use App\Models\Setting;
use App\Models\StockTransfer;
use App\Support\AuditLogger;
use App\Support\UnitContext;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class UnitManager extends Component
{
    public string $newUnitName = '';

    public string $newUnitCode = '';

    public function createUnit(): void
    {
        $this->authorize('settings.manage');
        $this->newUnitCode = strtoupper(trim($this->newUnitCode));
        $this->newUnitName = trim($this->newUnitName);
        if ($this->newUnitCode === '') {
            $number = (int) BusinessUnit::max('id') + 1;
            while (BusinessUnit::where('code', 'U'.$number)->exists()) {
                $number++;
            }
            $this->newUnitCode = 'U'.$number;
        }
        $this->validate(['newUnitName' => 'required|string|max:180', 'newUnitCode' => 'required|alpha_dash|max:20|unique:business_units,code']);
        DB::transaction(function () {
            $unit = BusinessUnit::create(['name' => $this->newUnitName, 'code' => $this->newUnitCode, 'is_active' => true, 'timezone' => config('erp.timezone'), 'sort_order' => (int) BusinessUnit::max('sort_order') + 1]);
            auth()->user()->businessUnits()->syncWithoutDetaching([$unit->id]);
            auth()->user()->unsetRelation('businessUnits');
            AuditLogger::record('business_unit.created', $unit, [], $unit->toArray(), null, $unit->id, auth()->user());
        });
        $this->newUnitName = '';
        $this->newUnitCode = '';
        $this->dispatch('units-changed');
        session()->flash('unitSuccess', 'New unit created. Assign staff access from Staff and access.');
    }

    public function removeUnit(int $id): void
    {
        $this->authorize('settings.manage');
        abort_unless(auth()->user()->hasUnitAccess($id), 403);
        DB::transaction(function () use ($id) {
            $unit = BusinessUnit::whereKey($id)->lockForUpdate()->firstOrFail();
            if ((int) Setting::get('units.default_id', app(UnitContext::class)->current(auth()->user())?->id) === $id) {
                $this->addError('units', 'Choose another default unit before removing this unit.');

                return;
            }
            if (BusinessUnit::active()->whereIn('id', auth()->user()->accessibleUnitIds())->count() <= 1) {
                $this->addError('units', 'Keep at least one active unit you can access.');

                return;
            }
            $busy = SalaryMonth::where('business_unit_id', $id)->whereRaw('COALESCE(salary_amount,0) <> (SELECT COALESCE(SUM(amount),0) FROM expenses WHERE expenses.salary_month_id = salary_months.id)')->exists()
             || SerializedUnit::where('current_unit_id', $id)->whereHas('activeCycle')->exists()
             || AccessoryStockBalance::where('business_unit_id', $id)->where('qty_on_hand', '>', 0)->exists()
             || PhoneRepair::where('business_unit_id', $id)->where('status', 'OUT')->exists()
             || ExternalDelivery::where('business_unit_id', $id)->where('status', 'OUT')->exists()
             || Sale::where('business_unit_id', $id)->where('due_total', '>', 0)->exists()
             || Purchase::where('business_unit_id', $id)->where(fn ($q) => $q->where('status', 'DRAFT')->orWhere('due_amount', '>', 0))->exists()
             || PurchaseLot::where('business_unit_id', $id)->whereHas('lines', fn ($q) => $q->where('status', 'PENDING'))->exists()
             || StockTransfer::open()->where(fn ($q) => $q->where('from_unit_id', $id)->orWhere('to_unit_id', $id))->exists();
            if ($busy) {
                $this->addError('units', 'Move remaining stock, settle salary and customer/supplier dues and finish open purchases, lots, transfers, repair and shop deliveries before removing this unit.');

                return;
            }
            $unit->update(['is_active' => false]);
            AuditLogger::record('business_unit.removed', $unit, ['is_active' => true], ['is_active' => false], 'Archived to preserve invoices and stock history', $id, auth()->user());
            $this->dispatch('units-changed');
            session()->flash('unitSuccess', 'Unit removed from active work. Its accounts and history are retained.');
        });
    }

    public function restoreUnit(int $id): void
    {
        $this->authorize('settings.manage');
        abort_unless(auth()->user()->hasUnitAccess($id), 403);
        $unit = BusinessUnit::findOrFail($id);
        $unit->update(['is_active' => true]);
        AuditLogger::record('business_unit.restored', $unit, ['is_active' => false], ['is_active' => true], null, $id, auth()->user());
        $this->dispatch('units-changed');
    }

    public function render()
    {
        $this->authorize('settings.manage');

        return view('livewire.settings.unit-manager', ['units' => BusinessUnit::whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get()]);
    }
}
