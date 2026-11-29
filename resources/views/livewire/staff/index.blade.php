<div>
    <x-erp.page-header title="Staff and access" subtitle="Add salary-only staff now; enable login and choose permissions later.">
        <x-slot:actions>
            @if ($canManage)
                <button type="button" wire:click="openModal" class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700">New staff account</button>
                <button type="button" wire:click="openSalaryMember" class="rounded-lg border border-indigo-300 px-3 py-2 text-sm text-indigo-700">+ Salary-only staff</button>
            @endif
        </x-slot:actions>
    </x-erp.page-header>

    @can('payroll.run')<a href="{{ route('staff.salary') }}" class="mb-3 inline-block text-sm font-semibold text-indigo-700">Monthly salary / advances →</a>@endcan
    <div class="overflow-hidden rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm">
                <thead class="bg-slate-50 text-left text-[11px] uppercase tracking-wider text-slate-500">
                    <tr>
                        <th class="px-4 py-2.5 font-semibold">Staff</th>
                        <th class="px-4 py-2.5 font-semibold">Role</th>
                        <th class="px-4 py-2.5 font-semibold">Units</th>
                        <th class="px-4 py-2.5 font-semibold">Designation</th>
                        <th class="px-4 py-2.5 font-semibold">Last login</th>
                        <th class="px-4 py-2.5 font-semibold">Status</th>
                        <th class="px-4 py-2.5"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($users as $user)
                        <tr wire:key="staff-{{ $user->id }}" class="hover:bg-slate-50/70">
                            <td class="px-4 py-2.5">
                                <p class="font-medium text-slate-800">{{ $user->name }}</p>
                                <p class="text-xs text-slate-500">{{ $user->email }} · {{ $user->staffProfile?->code ?? 'No staff code' }}</p>
                            </td>
                            <td class="px-4 py-2.5"><x-erp.badge tone="indigo">{{ $user->getRoleNames()->first() ?? 'Custom access' }}</x-erp.badge></td>
                            <td class="px-4 py-2.5">
                                <div class="flex flex-wrap gap-1">
                                    @forelse ($user->businessUnits as $unit)
                                        <span class="rounded bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-700">{{ $unit->name }}</span>
                                    @empty
                                        <span class="text-xs text-rose-600">No unit access</span>
                                    @endforelse
                                </div>
                            </td>
                            <td class="px-4 py-2.5 text-slate-600">{{ $user->staffProfile?->designation ?? '—' }}</td>
                            <td class="px-4 py-2.5 text-xs text-slate-500">{{ $user->last_login_at?->timezone(config('erp.timezone'))->format('d M Y, H:i') ?? 'Never' }}</td>
                            <td class="px-4 py-2.5"><x-erp.badge :tone="$user->is_active ? 'green' : 'red'">{{ $user->is_active ? 'Active' : 'Suspended' }}</x-erp.badge></td>
                            <td class="px-4 py-2.5 text-right">
                                @if ($canManage)
                                    <button type="button" wire:click="openModal({{ $user->id }})" class="rounded border border-slate-300 px-2 py-1 text-xs font-medium text-slate-700 hover:bg-slate-100">Edit</button>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($users->hasPages())
            <div class="border-t border-slate-200 px-4 py-3">{{ $users->links() }}</div>
        @endif
    </div>

    <section class="mt-4 rounded-xl bg-white p-4 shadow"><h2 class="font-semibold">Salary-only staff</h2>@forelse($members as $member)<div class="flex items-center justify-between border-b py-3 text-sm"><span>{{ $member->name }} · {{ $units->firstWhere('id',$member->business_unit_id)?->name }} · {{ $member->is_active ? 'Active' : 'Inactive' }}</span>@if($canManage)<button wire:click="openSalaryMember({{ $member->id }})" class="text-indigo-700">Edit / enable login</button>@endif</div>@empty<p class="py-3 text-sm text-slate-500">No salary-only staff yet.</p>@endforelse</section>
    @if(session('success'))<p class="mt-3 text-sm text-green-700">{{ session('success') }}</p>@endif
    @if ($modalOpen)
        <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/60 p-4 pt-16">
            <form wire:submit="save" class="w-full max-w-xl rounded-xl bg-white p-5 shadow-xl">
                <h2 class="text-base font-semibold text-slate-900">{{ $editingUserId ? 'Edit staff account' : ($loginEnabled ? 'New staff account' : 'Salary-only staff') }}</h2>

                <label class="mt-3 flex gap-2 text-sm"><input type="checkbox" wire:model.live="loginEnabled" @disabled($editingUserId)>Enable login account</label>
                @foreach($errors->all() as $error)<p class="text-sm text-rose-600">{{ $error }}</p>@endforeach
                <div class="mt-4 grid gap-3 sm:grid-cols-2">
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Name</label>
                        <input type="text" wire:model="name" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('name') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    @if($loginEnabled)
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Email (login)</label>
                        <input type="email" wire:model="email" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('email') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Phone</label>
                        <input type="text" wire:model="phone" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Designation</label>
                        <input type="text" wire:model="designation" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                    </div>
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">Role</label>
                        <select wire:model.live="role" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach ($roles as $roleOption)
                                <option value="{{ $roleOption }}">{{ ucfirst($roleOption) }}</option>
                            @endforeach
                        </select>
                        @error('role') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label class="text-xs font-semibold uppercase tracking-wide text-slate-600">{{ $editingUserId ? 'New password (optional)' : 'Password' }}</label>
                        <input type="password" wire:model="password" autocomplete="new-password" class="mt-1 w-full rounded-lg border-slate-300 text-sm focus:border-indigo-500 focus:ring-indigo-500">
                        @error('password') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    @if($role==='custom')<div class="sm:col-span-2 max-h-72 space-y-3 overflow-y-auto rounded border p-3">@foreach($permissionGroups as $group=>$permissions)<fieldset><legend class="font-semibold text-sm">{{ ucfirst($group) }}</legend><div class="grid gap-1 sm:grid-cols-2">@foreach($permissions as $permission)<label class="flex gap-2 text-xs"><input type="checkbox" wire:model="customPermissions" value="{{ $permission }}">{{ ucwords(str_replace(['.','_'],[' · ',' '],$permission)) }}</label>@endforeach</div></fieldset>@endforeach</div>@endif
                    @endif
                    <div class="sm:col-span-2">
                        <p class="text-xs font-semibold uppercase tracking-wide text-slate-600">Unit access</p>
                        <div class="mt-1 flex flex-wrap gap-3">
                            @foreach ($units as $unit)
                                <label class="flex items-center gap-1.5 text-sm text-slate-700">
                                    <input type="checkbox" value="{{ $unit->id }}" wire:model="unitIds" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500">
                                    {{ $unit->name }}
                                </label>
                            @endforeach
                        </div>
                        @error('unitIds') <p class="mt-1 text-xs text-rose-600">{{ $message }}</p> @enderror
                    </div>

                    <label class="flex items-center gap-2 text-sm text-slate-700 sm:col-span-2">
                        <input type="checkbox" wire:model="active" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"> {{ $loginEnabled ? 'Account active' : 'Staff active' }}
                    </label>
                    @error('active') <p class="text-xs text-rose-600 sm:col-span-2">{{ $message }}</p> @enderror
                </div>

                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" wire:click="$set('modalOpen', false)" class="rounded-lg border border-slate-300 px-3 py-2 text-sm font-medium text-slate-700 hover:bg-slate-50">Cancel</button>
                    <button type="submit" class="rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-700">Save staff</button>
                </div>
            </form>
        </div>
    @endif
</div>
