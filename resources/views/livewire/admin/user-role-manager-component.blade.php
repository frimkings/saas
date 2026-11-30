<div class="clinic-ui ui-page" data-livewire-root>
<div class="w-full">
    {{-- Header Section --}}
    <div class="mb-6">
        @if($fromOptical)<a href="{{ route('optical.dashboard') }}" class="mb-2 inline-block text-sm">← Back to Optical</a>@endif
        <x-ui.page-header title="Users" description="Your staff, their roles and whether they can sign in.">
            <x-ui.menu label="Import / export">
                <button type="button" wire:click="export" class="ui-menu-item" role="menuitem"><i class="fas fa-download" aria-hidden="true"></i>Export CSV</button>
                <button type="button" wire:click="openImport" class="ui-menu-item" role="menuitem"><i class="fas fa-file-csv" aria-hidden="true"></i>Import CSV</button>
            </x-ui.menu>
            <x-ui.button variant="primary" wire:click="create"><i class="fas fa-plus" aria-hidden="true"></i>Add staff member</x-ui.button>
        </x-ui.page-header>

        {{-- Statistics Cards --}}
        <div class="flex flex-wrap -mx-2 mb-6">
            <div class="w-full md:w-3/12 px-2 mb-4">
                <div class="ui-panel">
                    <div class="p-5">
                        <h6 class="text-slate-500 uppercase mb-2">Total Users</h6>
                        <h3 class="mb-0">{{ $stats['total'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="w-full md:w-3/12 px-2 mb-4">
                <div class="ui-panel">
                    <div class="p-5">
                        <h6 class="text-slate-500 uppercase mb-2">Active Users</h6>
                        <h3 class="mb-0 text-green-700">{{ $stats['active'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="w-full md:w-3/12 px-2 mb-4">
                <div class="ui-panel">
                    <div class="p-5">
                        <h6 class="text-slate-500 uppercase mb-2">Inactive Users</h6>
                        <h3 class="mb-0 text-red-700">{{ $stats['inactive'] }}</h3>
                    </div>
                </div>
            </div>
            <div class="w-full md:w-3/12 px-2 mb-4">
                <div class="ui-panel">
                    <div class="p-5">
                        <h6 class="text-slate-500 uppercase mb-2">Verified</h6>
                        <h3 class="mb-0 text-teal-700">{{ $stats['verified'] }}</h3>
                    </div>
                </div>
            </div>
        </div>
    </div>

    {{-- Search and Filter Section --}}
    @php
        $activeFilters = collect([$filterRole, $filterStatus, $filterEmailVerified, $filterDateFrom, $filterDateTo])->filter(fn ($v) => $v !== '' && $v !== null)->count();
        $fieldLabel = 'mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-500';
        $field = 'ui-input !py-2 text-sm';
    @endphp
    <div class="mb-6 rounded-xl border border-slate-200 bg-white shadow-sm">
        <div class="flex flex-wrap items-center gap-2 p-4">
            {{-- Search Bar --}}
            <div class="relative min-w-[14rem] flex-1">
                <label for="staff-search" class="sr-only">Search staff</label>
                <i class="fas fa-search pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-slate-400" aria-hidden="true"></i>
                <input id="staff-search" wire:model.live.debounce.400ms="search" type="search"
                    class="{{ $field }} !pl-9 {{ $search ? '!pr-9' : '' }}" placeholder="Search by name or email…">
                @if($search)
                    <button type="button" wire:click="$set('search', '')" class="absolute right-2 top-1/2 -translate-y-1/2 rounded px-1.5 text-slate-400 hover:text-slate-700" aria-label="Clear search">
                        <i class="fas fa-times" aria-hidden="true"></i>
                    </button>
                @endif
            </div>

            {{-- Filter Toggle & Actions --}}
            <div class="flex flex-wrap items-center gap-2">
                <button type="button" wire:click="$toggle('showFilters')" aria-expanded="{{ $showFilters ? 'true' : 'false' }}"
                    class="ui-button {{ $showFilters ? 'ui-button-primary' : 'ui-button-secondary' }} !py-2">
                    <i class="fas fa-filter mr-1" aria-hidden="true"></i> Filters
                    @if($activeFilters)
                        <span class="ml-1 inline-flex min-w-[1.25rem] justify-center rounded-full px-1.5 text-xs font-bold {{ $showFilters ? 'bg-white text-teal-700' : 'bg-teal-600 text-white' }}">{{ $activeFilters }}</span>
                    @endif
                </button>
                @if($activeFilters || $search)
                    <button type="button" wire:click="clearFilters" class="ui-button ui-button-secondary !py-2 text-red-700">
                        <i class="fas fa-times mr-1" aria-hidden="true"></i> Clear all
                    </button>
                @endif
                <label for="staff-per-page" class="sr-only">Rows per page</label>
                <select id="staff-per-page" wire:model.live="perPage" class="{{ $field }} !w-auto">
                    <option value="10">10 per page</option>
                    <option value="25">25 per page</option>
                    <option value="50">50 per page</option>
                    <option value="100">100 per page</option>
                </select>
            </div>
        </div>

        {{-- Advanced Filters Panel --}}
        @if($showFilters)
            <div class="grid grid-cols-1 gap-4 border-t border-slate-200 bg-slate-50/60 p-4 sm:grid-cols-2 lg:grid-cols-4">
                <div>
                    <label for="staff-role" class="{{ $fieldLabel }}">Role</label>
                    <select id="staff-role" wire:model.live="filterRole" class="{{ $field }}">
                        <option value="">All roles</option>
                        @foreach($availableRoles as $role)
                            <option value="{{ $role->name }}">{{ \App\Support\Access\RoleNames::label($role->name) }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="staff-status" class="{{ $fieldLabel }}">Status</label>
                    <select id="staff-status" wire:model.live="filterStatus" class="{{ $field }}">
                        <option value="">All statuses</option>
                        <option value="1">Active</option>
                        <option value="0">Inactive</option>
                    </select>
                </div>
                <div>
                    <label for="staff-verified" class="{{ $fieldLabel }}">Email verified</label>
                    <select id="staff-verified" wire:model.live="filterEmailVerified" class="{{ $field }}">
                        <option value="">All</option>
                        <option value="1">Verified</option>
                        <option value="0">Not verified</option>
                    </select>
                </div>
                <div>
                    <span class="{{ $fieldLabel }}">Added</span>
                    <x-date-range from="filterDateFrom" to="filterDateTo" presets="activity" clearable class="w-full" />
                </div>
            </div>
        @endif
    </div>

    {{-- Users Table --}}
    <div class="ui-panel">
        <div class="ui-table-wrap">
            <table class="ui-table mb-0">
                <thead class="">
                    <tr>
                        <th wire:click="sortBy('id')" style="cursor: pointer;">
                            ID
                            @if($sortField === 'id')
                                <i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }} ml-1"></i>
                            @endif
                        </th>
                        <th wire:click="sortBy('name')" style="cursor: pointer;">
                            User Details
                            @if($sortField === 'name')
                                <i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }} ml-1"></i>
                            @endif
                        </th>
                        <th>Roles</th>
                        <th class="text-center" wire:click="sortBy('is_active')" style="cursor: pointer;">
                            Status
                            @if($sortField === 'is_active')
                                <i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }} ml-1"></i>
                            @endif
                        </th>
                        <th class="text-center" wire:click="sortBy('email_verified_at')" style="cursor: pointer;">
                            Verified
                            @if($sortField === 'email_verified_at')
                                <i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }} ml-1"></i>
                            @endif
                        </th>
                        <th>Last Login</th>
                        <th wire:click="sortBy('created_at')" style="cursor: pointer;">
                            Created
                            @if($sortField === 'created_at')
                                <i class="fas fa-sort-{{ $sortDirection === 'asc' ? 'up' : 'down' }} ml-1"></i>
                            @endif
                        </th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($users as $user)
                        <tr wire:key="user-{{ $user->id }}">
                            <td>
                                <small class="text-slate-500">#{{ $user->id }}</small>
                            </td>
                            <td>
                                <div class="flex items-center">
                                    <div class="avatar-circle bg-teal-700 text-white mr-2" style="overflow:hidden">
                                        @if($user->avatar_url)
                                            <img src="{{ $user->avatar_url }}" alt="" style="width:100%;height:100%;object-fit:cover">
                                        @else
                                            {{ strtoupper(substr($user->name, 0, 1)) }}
                                        @endif
                                    </div>
                                    <div>
                                        <div class="font-semibold">{{ $user->name }}</div>
                                        <small class="text-slate-500">{{ $user->email }}</small>
                                        @if($user->clinic_staff_id)
                                            <br><small class="text-slate-500"><i class="fas fa-barcode mr-1"></i>{{ $user->clinic_staff_id }}</small>
                                        @endif
                                        @if($user->department)
                                            <br><small class="text-slate-500"><i class="fas fa-building mr-1"></i>{{ $user->department }}</small>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td>
                                @forelse($user->roles as $role)
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-teal-100 text-teal-800 mr-1">{{ \App\Support\Access\RoleNames::label($role->name) }}</span>
                                @empty
                                    <small class="text-slate-500 italic">No roles assigned</small>
                                @endforelse
                            </td>
                            <td class="text-center">
                                <div class="flex items-center gap-2">
                                    <input type="checkbox" 
                                        class="rounded border-slate-300 text-teal-700" 
                                        id="status-{{ $user->id }}"
                                        wire:click="toggleStatus({{ $user->id }})"
                                        title="Active in this clinic only"
                                        {{ $user->membership_status === 'active' ? 'checked' : '' }}>
                                    <label class="" for="status-{{ $user->id }}"></label>
                                </div>
                                <small class="block {{ $user->membership_status === 'active' ? 'text-green-700' : 'text-slate-500' }}">
                                    {{ $user->membership_status === 'active' ? 'Active' : 'Inactive' }}
                                </small>
                            </td>
                            <td class="text-center">
                                @if($user->email_verified_at)
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-green-100 text-green-800">
                                        <i class="fas fa-check-circle mr-1"></i> Verified
                                    </span>
                                @else
                                    <span class="inline-flex items-center rounded px-1.5 py-0.5 text-xs font-semibold bg-amber-100 text-amber-800">
                                        <i class="fas fa-exclamation-circle mr-1"></i> Pending
                                    </span>
                                @endif
                            </td>
                            <td>
                                @if($user->latestLogin)
                                    <div class="text-sm">{{ $user->latestLogin->login_at->diffForHumans() }}</div>
                                    <small class="text-slate-500">{{ $user->latestLogin->ip_address }}</small>
                                @else
                                    <small class="text-slate-500 italic">Never logged in</small>
                                @endif
                            </td>
                            <td>
                                <div class="text-sm">{{ $user->created_at->format('M d, Y') }}</div>
                                <small class="text-slate-500">{{ $user->created_at->format('h:i A') }}</small>
                            </td>
                            <td class="text-right">
                                <button wire:click="edit({{ $user->id }})"
                                    class="ui-button ui-button-sm ui-button-secondary"
                                    title="Edit user">
                                    <i class="fas fa-edit"></i>
                                </button>

                                <a href="{{ route('admin.users.access', $user) }}" @if($loop->first) data-tour="users-access" @endif
                                    class="ui-button ui-button-sm ui-button-secondary"
                                    title="Access: what this person can open and do">
                                    <i class="fas fa-user-shield"></i>
                                </a>

                                <button wire:click="openResetPassword({{ $user->id }})"
                                    class="ui-button ui-button-sm ui-button-secondary"
                                    title="Reset password">
                                    <i class="fas fa-key"></i>
                                </button>

                                <div class="inline-flex flex-wrap gap-1" role="group" x-data="{ confirmDelete: false }">
                                    <button x-show="!confirmDelete"
                                        @click="confirmDelete = true"
                                        class="ui-button ui-button-sm ui-button-danger"
                                        title="Remove from this clinic (their account and other clinics are kept)">
                                        <i class="fas fa-user-minus"></i>
                                    </button>
                                    <div x-show="confirmDelete" x-cloak class="inline-flex flex-wrap gap-1" role="group">
                                        <button wire:click="delete({{ $user->id }})"
                                            class="ui-button ui-button-sm ui-button-danger">
                                            Remove
                                        </button>
                                        <button @click="confirmDelete = false"
                                            class="ui-button ui-button-sm ui-button-secondary">
                                            Cancel
                                        </button>
                                    </div>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center py-12">
                                <i class="fas fa-users fa-3x text-slate-500 mb-4"></i>
                                <h5 class="text-slate-500">No users found</h5>
                                <p class="text-slate-500">Try adjusting your search or filter criteria</p>
                                @if($search || $filterRole || $filterStatus !== '' || $filterEmailVerified !== '')
                                    <button wire:click="clearFilters" class="ui-button ui-button-primary">
                                        Clear All Filters
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Pagination --}}
        @if($users->hasPages())
            <div class="border-t border-slate-200 px-4 py-2 bg-slate-50">
                {{ $users->links() }}
            </div>
        @endif
    </div>

    {{-- Create/Edit Modal --}}
    @if($isOpen)
    <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 show" style="display: block; background: rgba(0,0,0,0.5);" tabindex="-1" role="dialog">
        <div class="mx-auto my-8 w-full max-w-3xl" role="document">
            <div class="overflow-hidden rounded-xl bg-white text-slate-800 shadow-xl" style="max-height: 90vh;">
                {{-- Modal Header --}}
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3">
                    <h5 class="text-base font-semibold">
                        {{ $isEdit ? 'Update Staff Member' : 'Register New Staff Member' }}
                    </h5>
                    <button type="button" class="text-xl leading-none text-slate-500 hover:text-slate-800" wire:click="closeModal">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                {{-- Modal Body --}}
                <form wire:submit="store">
                    <div class="p-4" style="max-height: 60vh; overflow-y: auto;">
                        {{-- Name Field --}}
                        <div class="mb-4">
                            <label for="user-role-ma-name" class="font-semibold">
                                Full Name <span class="text-red-700">*</span>
                            </label>
                            <input id="user-role-ma-name" type="text" 
                                wire:model.live.debounce.400ms="name"
                                class="ui-input @error('name') is-invalid @enderror"
                                placeholder="Enter full name">
                            @error('name') 
                                <div class="ui-error">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- Email Field --}}
                        <div class="mb-4">
                            <label for="user-role-ma-email" class="font-semibold">
                                Email Address <span class="text-red-700">*</span>
                            </label>
                            <input id="user-role-ma-email" type="email" 
                                wire:model.live.debounce.400ms="email"
                                class="ui-input @error('email') is-invalid @enderror"
                                placeholder="email@example.com">
                            @error('email') 
                                <div class="ui-error">{{ $message }}</div>
                            @enderror
                        </div>

                        {{-- Password Field --}}
                        <div class="mb-4">
                            <label for="staff-password" class="font-semibold">
                                Password {{ $isEdit ? '' : '*' }}
                            </label>
                            <div class="flex items-stretch">
                                <input type="password"
                                    id="staff-password"
                                    wire:model.live.debounce.400ms="password"
                                    class="ui-input @error('password') is-invalid @enderror"
                                    placeholder="{{ $isEdit ? 'Leave blank to keep current password' : 'Enter secure password' }}">
                                <div class="flex">
                                    <button type="button"
                                        class="ui-button ui-button-secondary password-toggle"
                                        data-password-toggle="staff-password"
                                        aria-label="Show password"
                                        title="Show/hide password">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                                @error('password')
                                    <div class="ui-error">{{ $message }}</div>
                                @enderror
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">
                                {{ $isEdit ? 'Leave blank to keep the current password. ' : '' }}At least 6 characters, with letters and numbers. This is a starting password: they must choose their own when they first sign in.
                            </small>
                        </div>

                        {{-- Confirm Password Field --}}
                        <div class="mb-4">
                            <label for="staff-password-confirmation" class="font-semibold">
                                Confirm Password {{ $isEdit ? '' : '*' }}
                            </label>
                            <div class="flex items-stretch">
                                <input type="password"
                                    id="staff-password-confirmation"
                                    wire:model.live.debounce.400ms="password_confirmation"
                                    class="ui-input @error('password_confirmation') is-invalid @enderror"
                                    placeholder="{{ $isEdit ? 'Repeat new password when changing it' : 'Repeat secure password' }}">
                                <div class="flex">
                                    <button type="button"
                                        class="ui-button ui-button-secondary password-toggle"
                                        data-password-toggle="staff-password-confirmation"
                                        aria-label="Show confirm password"
                                        title="Show/hide password">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                                @error('password_confirmation')
                                    <div class="ui-error">{{ $message }}</div>
                                @enderror
                            </div>
                            @error('password') 
                                @if($message === 'The password confirmation does not match.')
                                    <small class="text-red-700">{{ $message }}</small>
                                @endif
                            @enderror
                        </div>

                        {{-- Roles Field --}}
                        <div class="mb-4">
                            <label class="font-semibold">
                                Role assignment <span class="text-red-700">*</span>
                            </label>
                            <div class="flex flex-wrap mb-2">
                                <div class="flex items-center gap-2 mr-6">
                                    <input type="radio" class="rounded border-slate-300 text-teal-700" id="roles-shared" wire:model.live="roleAssignmentMode" value="shared">
                                    <label class="" for="roles-shared">Same roles for all branches</label>
                                </div>
                                <div class="flex items-center gap-2">
                                    <input type="radio" class="rounded border-slate-300 text-teal-700" id="roles-custom" wire:model.live="roleAssignmentMode" value="custom">
                                    <label class="" for="roles-custom">Different roles per branch</label>
                                </div>
                            </div>
                            @error('roleAssignmentMode')<small class="text-red-700 block">{{ $message }}</small>@enderror
                            {{-- What each optical role opens (App\Support\OpticalAccess). --}}
                            @feature('optical')
                            <details class="text-sm text-slate-500 mb-2">
                                <summary class="font-semibold" style="cursor:pointer">Optical roles: what each can open</summary>
                                <ul class="mb-0 pl-4 mt-1">
                                    <li><b>Manager</b>: every optical screen, including purchasing, expenses, profit &amp; loss, settings and adding staff.</li>
                                    @foreach(\App\Support\OpticalAccess::ROLES as $roleName => $role)<li><b>{{ $roleName }}</b>: {{ $role['about'] }}</li>@endforeach
                                </ul>
                            </details>
                            @endfeature

                            @if($roleAssignmentMode === 'shared')
                            <input aria-label="Search roles" type="text"
                                wire:model.live.debounce.300ms="roleSearch"
                                placeholder="Search roles..."
                                class="ui-input ui-input-sm mb-2">

                            <div class="border border-slate-200 rounded-md p-2 bg-slate-50" style="max-height: 150px; overflow-y: auto;">
                                <div class="flex flex-wrap -mx-2">
                                    @forelse($allRoles as $role)
                                        <div class="w-full md:w-6/12 px-2 mb-2">
                                            <div class="flex items-center gap-2">
                                                <input type="checkbox"
                                                    class="rounded border-slate-300 text-teal-700"
                                                    id="role-{{ $role->id }}"
                                                    wire:model.live="selectedRoles"
                                                    value="{{ $role->name }}">
                                                <label class="" for="role-{{ $role->id }}">
                                                    {{ \App\Support\Access\RoleNames::label($role->name) }}
                                                </label>
                                            </div>
                                        </div>
                                    @empty
                                        <div class="w-full px-2">
                                            <p class="text-slate-500 text-center italic mb-0 text-sm">No roles match your search</p>
                                        </div>
                                    @endforelse
                                </div>
                            </div>
                            @error('selectedRoles')
                                <small class="text-red-700">{{ $message }}</small>
                            @enderror
                            @else
                                @if(empty($selectedBranchIds))
                                    <div class="rounded-lg border px-3 py-2 text-sm bg-white text-slate-700 border-slate-200 mb-0">Select the allowed branches below, then assign roles to each branch.</div>
                                @endif
                                @foreach($availableBranches->whereIn('id', array_map('intval', $selectedBranchIds)) as $branch)
                                    <div class="border border-slate-200 rounded-md p-2 mb-2 bg-slate-50">
                                        <div class="font-semibold text-sm mb-2">{{ $branch->name }} <span class="text-slate-500">({{ $branch->code }})</span></div>
                                        <div class="flex flex-wrap -mx-2">
                                            @foreach($availableRoles as $role)
                                                <div class="w-full md:w-6/12 px-2 mb-1">
                                                    <div class="flex items-center gap-2">
                                                        {{-- Each box asks the server to switch its one role; the key redraws it from what was saved. --}}
                                                        @php $hasRole = in_array($role->name, (array) ($branchRoles[$branch->id] ?? []), true); @endphp
                                                        <input type="checkbox" class="rounded border-slate-300 text-teal-700"
                                                            id="branch-{{ $branch->id }}-role-{{ $role->id }}"
                                                            wire:key="branch-{{ $branch->id }}-role-{{ $role->id }}-{{ $hasRole ? 'on' : 'off' }}"
                                                            wire:click="toggleBranchRole({{ $branch->id }}, @js($role->name))"
                                                            @checked($hasRole)>
                                                        <label class="" for="branch-{{ $branch->id }}-role-{{ $role->id }}">{{ \App\Support\Access\RoleNames::label($role->name) }}</label>
                                                    </div>
                                                </div>
                                            @endforeach
                                        </div>
                                        @error('branchRoles.'.$branch->id)<small class="text-red-700">{{ $message }}</small>@enderror
                                    </div>
                                @endforeach
                            @endif
                        </div>

                        <hr>
                        <p class="uppercase text-slate-500 font-semibold mb-4" style="font-size:.72rem;letter-spacing:.08em">
                            <i class="fas fa-code-branch mr-1"></i> Clinic &amp; Branch Access
                        </p>

                        <div class="flex flex-wrap -mx-2">
                            <div class="w-full md:w-6/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-membershipstatus" class="font-semibold text-sm">Membership Status <span class="text-red-700">*</span></label>
                                    <select id="user-role-ma-membershipstatus" wire:model="membershipStatus" class="ui-input @error('membershipStatus') is-invalid @enderror">
                                        <option value="active">Active</option>
                                        <option value="inactive">Inactive</option>
                                    </select>
                                    @error('membershipStatus')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            <div class="w-full md:w-6/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-staff-id" class="font-semibold text-sm">Staff ID</label>
                                    <input id="user-role-ma-staff-id" type="text" wire:model="staff_id" maxlength="30" class="ui-input @error('staff_id') is-invalid @enderror" placeholder="e.g. EMP-0042">
                                    <small class="mt-1 block text-xs text-slate-500">This clinic's own number for the person. Must be unique within this clinic.</small>
                                    @error('staff_id')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            <div class="w-full md:w-7/12 px-2">
                                <label class="font-semibold text-sm">Allowed Branches <span class="text-red-700">*</span></label>
                                <div class="border border-slate-200 rounded-md p-2 bg-slate-50" style="max-height:150px;overflow-y:auto">
                                    @forelse($availableBranches as $branch)
                                        <div class="flex items-center gap-2 mb-1">
                                            <input type="checkbox" class="rounded border-slate-300 text-teal-700" id="staff-branch-{{ $branch->id }}" wire:model.live="selectedBranchIds" value="{{ $branch->id }}">
                                            <label class="" for="staff-branch-{{ $branch->id }}">{{ $branch->name }} <small class="text-slate-500">({{ $branch->code }})</small></label>
                                        </div>
                                    @empty
                                        <span class="text-red-700 text-sm">Create an active branch before adding staff.</span>
                                    @endforelse
                                </div>
                                @error('selectedBranchIds')<small class="text-red-700">{{ $message }}</small>@enderror
                                @error('selectedBranchIds.*')<small class="text-red-700 block">{{ $message }}</small>@enderror
                            </div>
                            <div class="w-full md:w-5/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-defaultbranchid" class="font-semibold text-sm">Default Branch <span class="text-red-700">*</span></label>
                                    <select id="user-role-ma-defaultbranchid" wire:model="defaultBranchId" class="ui-input @error('defaultBranchId') is-invalid @enderror">
                                        <option value="">Select default</option>
                                        @foreach($availableBranches as $branch)
                                            @if(in_array($branch->id, array_map('intval', $selectedBranchIds)))
                                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                    @error('defaultBranchId')<div class="ui-error">{{ $message }}</div>@enderror
                                    <small class="mt-1 block text-xs text-slate-500">The branch opened immediately after login.</small>
                                </div>
                            </div>
                        </div>

                        <hr>
                        <p class="uppercase text-slate-500 font-semibold mb-4" style="font-size:.72rem;letter-spacing:.08em">
                            <i class="fas fa-id-card mr-1"></i> Staff Profile
                        </p>

                        <div class="flex flex-wrap -mx-2">
                            {{-- Phone --}}
                            <div class="w-full md:w-6/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-phone" class="font-semibold text-sm">Phone</label>
                                    <div class="flex items-stretch">
                                        <div class="flex">
                                            <span class="flex items-center border border-slate-300 bg-slate-50 px-2 text-sm text-slate-600"><i class="fas fa-phone text-slate-500"></i></span>
                                        </div>
                                        <input id="user-role-ma-phone" type="text"
                                            wire:model="phone"
                                            class="ui-input @error('phone') is-invalid @enderror"
                                            placeholder="+63 912 345 6789">
                                        @error('phone')<div class="ui-error">{{ $message }}</div>@enderror
                                    </div>
                                </div>
                            </div>
                            {{-- Gender --}}
                            <div class="w-full md:w-4/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-gender" class="font-semibold text-sm">Gender</label>
                                    <select id="user-role-ma-gender" wire:model="gender"
                                            class="ui-input @error('gender') is-invalid @enderror">
                                        <option value="">— Select —</option>
                                        <option value="Male">Male</option>
                                        <option value="Female">Female</option>
                                        <option value="Other">Other</option>
                                    </select>
                                    @error('gender')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            {{-- Date of Birth --}}
                            <div class="w-full md:w-4/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-date-of-birth" class="font-semibold text-sm">Date of Birth</label>
                                    <input id="user-role-ma-date-of-birth" type="date"
                                        wire:model="date_of_birth"
                                        class="ui-input @error('date_of_birth') is-invalid @enderror">
                                    @error('date_of_birth')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            {{-- Hire Date --}}
                            <div class="w-full md:w-4/12 px-2">
                                <div class="mb-4">
                                    <label for="user-role-ma-hire-date" class="font-semibold text-sm">Hire Date</label>
                                    <input id="user-role-ma-hire-date" type="date"
                                        wire:model="hire_date"
                                        class="ui-input @error('hire_date') is-invalid @enderror">
                                    @error('hire_date')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                            {{-- Department --}}
                            <div class="w-full md:w-full px-2">
                                <div class="mb-0">
                                    <label for="user-role-ma-department" class="font-semibold text-sm">Department</label>
                                    <input id="user-role-ma-department" type="text"
                                        wire:model="department"
                                        class="ui-input @error('department') is-invalid @enderror"
                                        placeholder="e.g. Ophthalmology, Administration">
                                    @error('department')<div class="ui-error">{{ $message }}</div>@enderror
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Modal Footer --}}
                    <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3">
                        <button type="button" class="ui-button ui-button-secondary" wire:click="closeModal">
                            Cancel
                        </button>
                        <button type="submit" class="ui-button ui-button-primary">
                            {{ $isEdit ? 'Save Changes' : 'Create Staff Member' }}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- Admin Reset Password Modal --}}
    @if($isResetOpen)
    <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 show" style="display: block; background: rgba(0,0,0,0.5);" tabindex="-1" role="dialog">
        <div class="mx-auto my-8 w-full max-w-sm" role="document">
            <div class="overflow-hidden rounded-xl bg-white text-slate-800 shadow-xl">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3" style="background: linear-gradient(135deg,#0f3460,#0d7377); color:#fff;">
                    <h5 class="text-base font-semibold">
                        <i class="fas fa-key mr-2"></i> Reset Password
                    </h5>
                    <button type="button" class="text-xl leading-none text-slate-500 hover:text-slate-800" wire:click="closeResetModal" style="color:#fff; opacity:1;">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>

                <form wire:submit="doResetPassword">
                    <div class="p-4">
                        <div class="text-center mb-4">
                            <div class="inline-flex items-center justify-center rounded-full mb-2"
                                style="width:48px;height:48px;background:linear-gradient(135deg,#0f3460,#0d7377);">
                                <i class="fas fa-user text-white"></i>
                            </div>
                            <div class="font-semibold">{{ $resetUserName }}</div>
                            <small class="text-slate-500">Setting a new password for this account</small>
                        </div>

                        {{-- Better: they choose their own, from a link to their email. --}}
                        <div class="mb-4 rounded-lg border border-teal-200 bg-teal-50 p-3 text-sm text-teal-900">
                            <p class="!mb-2">Email them a link to choose their own password. It works once, for {{ \App\Models\PasswordResetRequest::LINK_MINUTES }} minutes.</p>
                            <button type="button" class="ui-button ui-button-secondary ui-button-sm" wire:click="emailResetLink" wire:loading.attr="disabled" wire:target="emailResetLink">
                                <i class="fas fa-envelope mr-1" aria-hidden="true"></i> Email a reset link
                            </button>
                        </div>
                        <p class="!mb-3 text-xs font-semibold uppercase tracking-wide text-slate-500">Or set a starting password</p>

                        <div class="mb-4">
                            <label for="reset-password" class="font-semibold text-sm">New Password <span class="text-red-700">*</span></label>
                            <div class="flex items-stretch">
                                <input type="password"
                                    id="reset-password"
                                    wire:model.live.debounce.400ms="newPassword"
                                    class="ui-input @error('newPassword') is-invalid @enderror"
                                    placeholder="6+ characters, letters and numbers">
                                <div class="flex">
                                    <button type="button"
                                        class="ui-button ui-button-secondary password-toggle"
                                        data-password-toggle="reset-password"
                                        aria-label="Show new password"
                                        title="Show/hide password">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                                @error('newPassword')
                                    <div class="ui-error">{{ $message }}</div>
                                @enderror
                            </div>
                            <small class="mt-1 block text-xs text-slate-500">At least 6 characters, with letters and numbers. Give it to them in person: they must change it when they next sign in.</small>
                        </div>

                        <div class="mb-0">
                            <label for="reset-password-confirmation" class="font-semibold text-sm">Confirm Password <span class="text-red-700">*</span></label>
                            <div class="flex items-stretch">
                                <input type="password"
                                    id="reset-password-confirmation"
                                    wire:model.live.debounce.400ms="newPasswordConfirmation"
                                    class="ui-input @error('newPasswordConfirmation') is-invalid @enderror"
                                    placeholder="Repeat new password">
                                <div class="flex">
                                    <button type="button"
                                        class="ui-button ui-button-secondary password-toggle"
                                        data-password-toggle="reset-password-confirmation"
                                        aria-label="Show confirm password"
                                        title="Show/hide password">
                                        <i class="fas fa-eye"></i>
                                    </button>
                                </div>
                                @error('newPasswordConfirmation')
                                    <div class="ui-error">{{ $message }}</div>
                                @enderror
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3">
                        <button type="button" class="ui-button ui-button-secondary ui-button-sm" wire:click="closeResetModal">Cancel</button>
                        <button type="submit" class="ui-button ui-button-sm text-white ui-button-secondary"
                            style="background:linear-gradient(135deg,#0f3460,#0d7377);">
                            <i class="fas fa-check mr-1"></i> Reset Password
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif

    {{-- CSV Import Modal --}}
    @if($isImportOpen)
    <div class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-slate-900/50 p-4 show" style="display: block; background: rgba(0,0,0,0.5);" tabindex="-1" role="dialog">
        <div class="mx-auto my-8 w-full max-w-3xl" role="document">
            <div class="overflow-hidden rounded-xl bg-white text-slate-800 shadow-xl">
                <div class="flex items-center justify-between gap-3 border-b border-slate-200 px-4 py-3 bg-green-600 text-white">
                    <h5 class="text-base font-semibold">
                        <i class="fas fa-file-csv mr-2"></i> Bulk Import Staff
                    </h5>
                    <button type="button" class="text-xl leading-none hover:text-slate-800 text-white" wire:click="closeImportModal">
                        <span>&times;</span>
                    </button>
                </div>

                <div class="p-4">

                    {{-- Instructions --}}
                    <div class="rounded-lg border px-3 py-2 text-sm border-sky-200 bg-sky-50 text-sky-900 border-0 mb-6">
                        <i class="fas fa-info-circle mr-1"></i>
                        Upload a <strong>.csv</strong> file with one staff member per row.
                        Required columns: <code>name</code>, <code>email</code>, <code>password</code>, <code>role</code>.
                        Optional: <code>phone</code>, <code>staff_id</code>, <code>gender</code>, <code>date_of_birth</code>, <code>department</code>, <code>hire_date</code>.
                        <br>
                        <button wire:click="downloadTemplate" class="ui-button ui-button-link ui-button-sm p-0 mt-1">
                            <i class="fas fa-download mr-1"></i> Download template CSV
                        </button>
                    </div>

                    {{-- File input --}}
                    @if(empty($importResults))
                        <div class="mb-4">
                            <label for="user-role-ma-importfile" class="font-semibold">Select CSV File <span class="text-red-700">*</span></label>
                            <input id="user-role-ma-importfile" type="file" data-max-kb="2048"
                                   wire:model.live="importFile"
                                   accept=".csv,.txt"
                                   class="form-control-file @error('importFile') is-invalid @enderror">
                            @error('importFile')
                                <div class="text-red-700 text-sm mt-1">{{ $message }}</div>
                            @enderror
                            <div wire:loading wire:target="importFile" class="text-slate-500 text-sm mt-1">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Uploading…
                            </div>
                        </div>
                    @endif

                    {{-- Results --}}
                    @if(!empty($importResults))
                        <div class="flex flex-wrap -mx-2 mb-4">
                            <div class="w-full md:w-6/12 px-2">
                                <div class="border border-slate-200 text-center p-4" style="background:#eaf7ee;">
                                    <div class="text-lg font-semibold text-green-700 mb-0">{{ $importResults['created'] }}</div>
                                    <small class="text-slate-500">Imported</small>
                                </div>
                            </div>
                            <div class="w-full md:w-6/12 px-2">
                                <div class="border border-slate-200 text-center p-4" style="background:#fdecee;">
                                    <div class="text-lg font-semibold text-red-700 mb-0">{{ $importResults['skipped'] }}</div>
                                    <small class="text-slate-500">Skipped / Errors</small>
                                </div>
                            </div>
                        </div>

                        @if(!empty($importResults['errors']))
                            <div class="border border-slate-200 rounded-md p-4 bg-slate-50" style="max-height:200px;overflow-y:auto;">
                                @foreach($importResults['errors'] as $err)
                                    <div class="text-sm text-red-700 mb-1">
                                        <i class="fas fa-exclamation-circle mr-1"></i>{{ $err }}
                                    </div>
                                @endforeach
                            </div>
                        @endif

                        <button wire:click="$set('importResults', [])" class="ui-button ui-button-sm ui-button-secondary mt-4">
                            <i class="fas fa-redo mr-1"></i> Import Another File
                        </button>
                    @endif

                </div>

                <div class="flex flex-wrap justify-end gap-2 border-t border-slate-200 bg-slate-50 px-4 py-3">
                    <button type="button" class="ui-button ui-button-secondary" wire:click="closeImportModal">
                        {{ empty($importResults) ? 'Cancel' : 'Close' }}
                    </button>
                    @if(empty($importResults))
                        <button type="button"
                                class="ui-button ui-button-primary"
                                wire:click="importCsv"
                                wire:loading.attr="disabled"
                                wire:target="importCsv"
                                @if(!$importFile) disabled @endif>
                            <span wire:loading.remove wire:target="importCsv">
                                <i class="fas fa-upload mr-1"></i> Import
                            </span>
                            <span wire:loading wire:target="importCsv">
                                <i class="fas fa-spinner fa-spin mr-1"></i> Importing…
                            </span>
                        </button>
                    @endif
                </div>
            </div>
        </div>
    </div>
    @endif

</div>

{{-- Custom Styles --}}
<style>
    [x-cloak] { display: none !important; }
    
    .avatar-circle {
        width: 40px;
        height: 40px;
        border-radius: 50%;
        display: flex;
        align-items: center;
        justify-content: center;
        font-weight: bold;
        flex-shrink: 0;
    }
    
    .table td {
        vertical-align: middle;
    }
    
    .custom-switch .custom-control-label::before {
        cursor: pointer;
    }
    
    .custom-switch .custom-control-input:checked ~ .custom-control-label::before {
        background-color: #28a745;
        border-color: #28a745;
    }
</style>

<script>
    document.addEventListener('click', function (event) {
        const button = event.target.closest('[data-password-toggle]');
        if (!button) {
            return;
        }

        const input = document.getElementById(button.dataset.passwordToggle);
        const icon = button.querySelector('i');

        if (!input || !icon) {
            return;
        }

        const isPassword = input.type === 'password';
        input.type = isPassword ? 'text' : 'password';
        icon.classList.toggle('fa-eye', !isPassword);
        icon.classList.toggle('fa-eye-slash', isPassword);
        button.setAttribute('aria-label', isPassword ? 'Hide password' : 'Show password');
    });
</script>
</div>
