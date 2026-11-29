<?php

declare(strict_types=1);

namespace App\Livewire\Payroll;

use App\Domain\Payroll\SalaryService;
use App\Models\BusinessUnit;
use App\Models\SalaryMonth;
use App\Models\StaffMember;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\Money;
use App\Support\UnitContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

#[Layout('layouts.app')]
class SalaryIndex extends Component
{
    public string $unitId = '';

    public string $month = '';

    public array $salaryInputs = [];

    public bool $addStaffOpen = false;

    public string $newStaffName = '';

    public string $newStaffSalary = '';

    public function openAddStaff(): void
    {
        $this->authorize('payroll.run');
        abort_unless(auth()->user()->hasUnitAccess((int) $this->unitId), 403);
        $this->newStaffName = '';
        $this->newStaffSalary = '';
        $this->resetErrorBag();
        $this->addStaffOpen = true;
    }

    public function saveNewStaff(): void
    {
        $this->authorize('payroll.run');
        abort_unless(auth()->user()->hasUnitAccess((int) $this->unitId), 403);
        $this->newStaffName = trim($this->newStaffName);
        $this->validate(['newStaffName' => 'required|string|max:120', 'newStaffSalary' => 'nullable|numeric|decimal:0,2|min:0|max:999999999', 'month' => 'required|date_format:Y-m']);
        DB::transaction(function () {
            $unit = BusinessUnit::active()->whereKey($this->unitId)->lockForUpdate()->firstOrFail();
            $normalized = mb_strtolower($this->newStaffName);
            if (StaffMember::where('business_unit_id', $unit->id)->where('normalized_name', $normalized)->exists() || User::whereHas('businessUnits', fn ($q) => $q->where('business_units.id', $unit->id))->whereRaw('LOWER(name) = ?', [$normalized])->exists()) {
                throw ValidationException::withMessages(['newStaffName' => 'This staff member already exists in this unit. Use their salary row below.']);
            }
            $member = StaffMember::create(['business_unit_id' => $unit->id, 'name' => $this->newStaffName, 'normalized_name' => $normalized, 'is_active' => true]);
            if ($this->newStaffSalary !== '') {
                app(SalaryService::class)->configure($unit->id, 'member:'.$member->id, $this->month, $this->newStaffSalary, auth()->user());
            }
            AuditLogger::record('staff_member.created', $member, [], ['name' => $member->name], 'Added from Staff salary', $unit->id, auth()->user());
        });
        $this->addStaffOpen = false;
        $this->newStaffName = '';
        $this->newStaffSalary = '';
        session()->flash('success', 'Staff added to this salary list. Login is optional and can be enabled later from Staff & access.');
    }

    public function mount(UnitContext $units): void
    {
        $this->authorize('payroll.run');
        $this->unitId = (string) $units->requireCurrent(auth()->user())->id;
        $this->month = BusinessClock::today()->format('Y-m');
    }

    public function updatedMonth(): void
    {
        $this->salaryInputs = [];
    }

    public function updatedUnitId(): void
    {
        $this->salaryInputs = [];
    }

    public function setSalary(string $key, SalaryService $salary): void
    {
        $this->authorize('payroll.run');
        $salary->configure((int) $this->unitId, $key, $this->month, $this->salaryInputs[$key] ?? '', auth()->user());
        session()->flash('success', 'Monthly salary saved. This rate applies from the selected month.');
    }

    public function finalize(int $id, SalaryService $salary): void
    {
        $this->authorize('payroll.run');
        $record = SalaryMonth::findOrFail($id);
        abort_unless((string) $record->business_unit_id === $this->unitId && $record->salary_month === $this->month, 403);
        $salary->finalize($id, auth()->user());
        session()->flash('success', 'Salary month finalized. Advances were applied to salary payable.');
    }

    public function finalizeKey(string $key, SalaryService $salary): void
    {
        $this->authorize('payroll.run');
        $unit = BusinessUnit::findOrFail((int) $this->unitId);
        abort_unless(auth()->user()->hasUnitAccess($unit->id), 403);

        [$type, $id] = explode(':', $key);
        $person = $type === 'user' ? User::findOrFail($id) : StaffMember::findOrFail($id);

        $record = $salary->month($unit, $person, $this->month);
        $salary->finalize($record->id, auth()->user());
        session()->flash('success', 'Salary month finalized. Advances were applied to salary payable.');
    }

    public function render(SalaryService $salary)
    {
        $this->authorize('payroll.run');
        $this->validate(['month' => ['required', 'date_format:Y-m']]);
        abort_unless(auth()->user()->hasUnitAccess((int) $this->unitId), 403);
        $users = User::whereNotIn('id', StaffMember::where('business_unit_id', $this->unitId)->whereNotNull('user_id')->select('user_id'))->with('staffProfile')->where('is_active', true)->whereHas('businessUnits', fn ($q) => $q->where('business_units.id', $this->unitId))->get();
        $members = StaffMember::where('business_unit_id', $this->unitId)->where('is_active', true)->get();
        $records = SalaryMonth::with('expenses')->where('business_unit_id', $this->unitId)->where('salary_month', $this->month)->get()->keyBy('recipient_key');
        $rows = [];
        foreach ($users->concat($members)->sortBy('name') as $person) {
            $key = ($person instanceof User ? 'user:' : 'member:').$person->id;
            $record = $records->get($key);
            $effective = $salary->rate((int) $this->unitId, $key, $this->month, $person instanceof User ? $person : null);
            $base = $record?->finalized_at ? $record->salary_amount : ($effective ?? $record?->salary_amount);
            $paid = $record ? $record->expenses->reduce(fn (Money $sum, $expense) => $sum->add($expense->amount), Money::zero()) : Money::zero();
            $this->salaryInputs[$key] ??= $base ?? '';
            $rows[] = ['key' => $key, 'name' => $person->name, 'salary' => $base, 'paid' => $paid, 'balance' => $base === null ? null : Money::of($base)->sub($paid), 'record' => $record];
        }

        return view('livewire.payroll.salaries', ['rows' => $rows, 'units' => BusinessUnit::whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get(), 'currency' => config('erp.currency.symbol')]);
    }
}
