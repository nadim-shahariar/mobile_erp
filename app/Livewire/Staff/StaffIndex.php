<?php

namespace App\Livewire\Staff;

use App\Models\BusinessUnit;
use App\Models\StaffMember;
use App\Models\StaffProfile;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\BusinessClock;
use App\Support\Permissions;
use App\Support\UnitContext;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithPagination;

#[Layout('layouts.app')]
class StaffIndex extends Component
{
    use WithPagination;

    public bool $modalOpen = false;

    #[Locked]
    public ?int $editingUserId = null;

    #[Locked]
    public ?int $editingMemberId = null;

    public bool $loginEnabled = true;

    public string $name = '';

    public string $email = '';

    public string $phone = '';

    public string $role = 'staff';

    public string $designation = '';

    public ?string $password = null;

    public bool $active = true;

    public array $unitIds = [];

    public array $customPermissions = [];

    public function mount(): void
    {
        $this->authorize('staff.view');
    }

    public function openModal(?int $userId = null): void
    {
        $this->authorize('staff.manage');
        $this->resetErrorBag();
        $this->editingUserId = $userId;
        $this->editingMemberId = null;
        $this->loginEnabled = true;
        $this->name = '';
        $this->email = '';
        $this->phone = '';
        $this->role = 'staff';
        $this->designation = '';
        $this->active = true;
        $this->unitIds = [];
        $this->password = null;
        $this->customPermissions = [];
        if ($userId) {
            $user = User::with('businessUnits', 'staffProfile', 'roles', 'permissions')->findOrFail($userId);
            abort_unless(array_diff($user->accessibleUnitIds(), auth()->user()->accessibleUnitIds()) === [] && (auth()->user()->isOwner() || ! $user->isOwner()), 403);
            $this->name = $user->name;
            $this->email = $user->email;
            $this->phone = $user->phone ?? '';
            $this->role = $user->getRoleNames()->first() ?? 'custom';
            $this->designation = $user->staffProfile?->designation ?? '';
            $this->active = $user->is_active;
            $this->unitIds = $user->accessibleUnitIds();
            $this->customPermissions = $user->getAllPermissions()->pluck('name')->all();
        }
        $this->modalOpen = true;
    }

    public function openSalaryMember(?int $id = null): void
    {
        $this->openModal();
        $this->editingMemberId = $id;
        $this->loginEnabled = false;
        $this->unitIds = [app(UnitContext::class)->requireCurrent(auth()->user())->id];
        if ($id) {
            $member = StaffMember::findOrFail($id);
            abort_unless(auth()->user()->hasUnitAccess($member->business_unit_id), 403);
            if ($member->user_id) {
                $this->openModal($member->user_id);
                $this->editingMemberId = $id;

                return;
            }
            $this->name = $member->name;
            $this->active = $member->is_active;
            $this->unitIds = [$member->business_unit_id];
        }
    }

    public function updatedRole(): void
    {
        $this->customPermissions = Permissions::roleMatrix()[$this->role] ?? [];
    }

    public function save(): void
    {
        $this->authorize('staff.manage');
        $actor = auth()->user();
        $this->name = trim($this->name);
        $this->email = mb_strtolower(trim($this->email));
        $this->validate(['name' => 'required|string|max:120', 'active' => 'boolean', 'unitIds' => 'required|array|min:1', 'unitIds.*' => ['integer', Rule::in($actor->accessibleUnitIds())], 'loginEnabled' => 'boolean']);
        $member = $this->editingMemberId ? StaffMember::findOrFail($this->editingMemberId) : null;
        if ($member) {
            abort_unless($actor->hasUnitAccess($member->business_unit_id), 403);
        }
        if (! $this->loginEnabled && ! $this->editingUserId) {
            if (count($this->unitIds) !== 1 || ($member && (int) $this->unitIds[0] !== $member->business_unit_id)) {
                $this->addError('unitIds', 'Salary-only staff belongs to one unit. Keep its original unit to retain salary history.');

                return;
            }
            $normalized = mb_strtolower($this->name);
            if (StaffMember::where('business_unit_id', (int) $this->unitIds[0])->where('normalized_name', $normalized)->when($member, fn ($q) => $q->whereKeyNot($member->id))->exists()) {
                $this->addError('name', 'A salary staff member already uses this name in this unit.');

                return;
            }
            DB::transaction(function () use ($member, $normalized, $actor) {
                $target = $member ?? new StaffMember;
                $target->fill(['name' => $this->name, 'normalized_name' => $normalized, 'business_unit_id' => (int) $this->unitIds[0], 'is_active' => $this->active])->save();
                AuditLogger::record('staff_member.saved', $target, [], ['name' => $target->name, 'is_active' => $target->is_active], null, $target->business_unit_id, $actor);
            });
            $this->modalOpen = false;
            session()->flash('success', 'Salary-only staff saved. No login account was created.');

            return;
        }
        $this->validate(['email' => ['required', 'email', 'max:190', Rule::unique('users', 'email')->ignore($this->editingUserId)], 'password' => [$this->editingUserId ? 'nullable' : 'required', 'string', 'min:8', 'max:190'], 'phone' => 'nullable|string|max:32', 'designation' => 'nullable|string|max:120', 'role' => ['required', Rule::in([...array_keys(Permissions::roleMatrix()), 'custom'])], 'customPermissions' => 'array', 'customPermissions.*' => [Rule::in(Permissions::ALL)]]);
        $target = $this->editingUserId ? User::findOrFail($this->editingUserId) : new User;
        if ($target->exists) {
            abort_unless(array_diff($target->accessibleUnitIds(), $actor->accessibleUnitIds()) === [] && ($actor->isOwner() || ! $target->isOwner()), 403);
        }
        $grants = $this->role === 'custom' ? $this->customPermissions : Permissions::roleMatrix()[$this->role];
        if (! $actor->isOwner() && ($this->role === 'owner' || array_diff($grants, $actor->getAllPermissions()->pluck('name')->all()) !== [] || ($this->role === 'custom' && array_intersect($grants, Permissions::SENSITIVE) !== []))) {
            $this->addError('role', 'Only an owner can grant these permissions.');

            return;
        }
        if ($target->id === $actor->id && (! $this->active || $this->role !== ($actor->getRoleNames()->first() ?? 'custom') || array_diff($actor->accessibleUnitIds(), array_map('intval', $this->unitIds)) !== [] || ($this->role === 'custom' && array_diff($actor->getAllPermissions()->pluck('name')->all(), $grants) !== []))) {
            $this->addError('role', 'You cannot remove your own role, permissions or unit access.');

            return;
        }
        if ($member && ! in_array($member->business_unit_id, array_map('intval', $this->unitIds), true)) {
            $this->addError('unitIds', 'Keep the salary staff’s original unit assigned.');

            return;
        }
        DB::transaction(function () use ($target, $actor, $member, $grants) {
            if ($member) {
                $member = StaffMember::whereKey($member->id)->lockForUpdate()->firstOrFail();
                if ($member->user_id && (int) $member->user_id !== (int) $this->editingUserId) {
                    throw ValidationException::withMessages(['email' => 'This salary staff already has a login. Refresh and edit that account.']);
                }
            }
            $target->fill(['name' => $this->name, 'email' => $this->email, 'phone' => $this->phone ?: null, 'is_active' => $this->active]);
            if ($this->password) {
                $target->password = $this->password;
            } $target->save();
            $target->syncRoles($this->role === 'custom' ? [] : [$this->role]);
            $target->syncPermissions($this->role === 'custom' ? $grants : []);
            $target->businessUnits()->sync($this->unitIds);
            StaffProfile::updateOrCreate(['user_id' => $target->id], ['code' => $target->staffProfile?->code ?? 'EMP-'.str_pad((string) $target->id, 5, '0', STR_PAD_LEFT), 'designation' => $this->designation ?: null, 'joined_at' => $target->staffProfile?->joined_at ?? BusinessClock::today()->toDateString()]);
            if ($member) {
                $duplicate = StaffMember::where('business_unit_id', $member->business_unit_id)->where('normalized_name', mb_strtolower($this->name))->whereKeyNot($member->id)->exists();
                if ($duplicate) {
                    throw ValidationException::withMessages(['name' => 'Another salary staff member already uses this name.']);
                }
                $member->update(['name' => $this->name, 'normalized_name' => mb_strtolower($this->name), 'user_id' => $target->id, 'is_active' => $this->active]);
            }
            foreach (StaffMember::where('user_id', $target->id)->get() as $linked) {
                if (StaffMember::where('business_unit_id', $linked->business_unit_id)->where('normalized_name', mb_strtolower($this->name))->whereKeyNot($linked->id)->exists()) {
                    throw ValidationException::withMessages(['name' => 'Another salary staff member already uses this name in an assigned unit.']);
                }
            }
            StaffMember::where('user_id', $target->id)->update(['name' => $this->name, 'normalized_name' => mb_strtolower($this->name), 'is_active' => $this->active]);
            AuditLogger::record('staff.account_saved', $target, [], ['name' => $target->name, 'role' => $this->role, 'permissions' => $grants, 'units' => $this->unitIds], null, null, $actor);
        });
        $this->password = null;
        $this->modalOpen = false;
        session()->flash('success', 'Staff login and permissions saved. Existing salary history is retained.');
    }

    public function render(): View
    {
        return view('livewire.staff.index', ['users' => User::with('roles', 'businessUnits', 'staffProfile')->where(fn ($visible) => $visible->whereHas('businessUnits', fn ($q) => $q->whereIn('business_units.id', auth()->user()->accessibleUnitIds()))->orWhereDoesntHave('businessUnits'))->orderBy('name')->paginate(25), 'members' => StaffMember::whereIn('business_unit_id', auth()->user()->accessibleUnitIds())->whereNull('user_id')->orderBy('name')->get(), 'units' => BusinessUnit::whereIn('id', auth()->user()->accessibleUnitIds())->ordered()->get(), 'canManage' => auth()->user()->can('staff.manage'), 'roles' => [...array_keys(Permissions::roleMatrix()), 'custom'], 'permissionGroups' => collect(Permissions::ALL)->groupBy(fn ($p) => explode('.', $p)[0])]);
    }
}
