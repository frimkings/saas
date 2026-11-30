<?php

namespace App\Livewire\Admin;

use App\Models\Branch;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use App\Services\SubscriptionService;
use Livewire\Component;

class BranchManagementComponent extends Component
{
    public string $code = '';
    public string $name = '';
    public string $address = '';
    public string $contact = '';
    public string $email = '';
    public string $timezone = 'UTC';

    public function save(): void
    {
        $clinic = $this->context()->requireClinic();
        $allowance = app(SubscriptionService::class)->branchAllowance($clinic);
        if (! $allowance['can_add']) {
            $message = ! $allowance['permitted']
                ? 'Your clinic subscription is not active. Contact the platform administrator.'
                : 'Your subscription branch limit has been reached. Upgrade the plan or purchase another branch.';
            $this->addError('code', $message);
            return;
        }
        $data = $this->validate([
            'code' => ['required', 'string', 'max:30', Rule::unique('branches')->where('clinic_id', $clinic->id)],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'contact' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'timezone' => ['required', 'timezone'],
        ]);
        $branch = $clinic->branches()->create($data + ['is_active' => true, 'receipt_prefix' => strtoupper($data['code'])]);
        $branch->users()->attach(auth()->id(), ['status' => 'active', 'is_default' => false, 'joined_at' => now()]);
        foreach (auth()->user()->roles->pluck('id') as $roleId) {
            DB::table('branch_user_role')->insertOrIgnore([
                'branch_id' => $branch->id, 'user_id' => auth()->id(), 'role_id' => $roleId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $this->reset(['code', 'name', 'address', 'contact', 'email']);
        $this->dispatch('notify', type: 'success', message: 'Branch created successfully.');
    }

    public function toggle(int $id): void
    {
        $clinic = $this->context()->requireClinic();
        $branch = $clinic->branches()->whereKey($id)->firstOrFail();
        abort_if($branch->is_default && $branch->is_active, 422, 'The default branch cannot be disabled.');
        if (! $branch->is_active && ! app(SubscriptionService::class)->branchAllowance($clinic)['can_add']) {
            $this->dispatch('notify', type: 'error', message: 'Your subscription branch limit has been reached.');
            return;
        }
        $branch->update(['is_active' => ! $branch->is_active]);
    }

    /**
     * Mark a branch whose optical lab glazes for the clinic's other branches (e.g. Accra for
     * Kumasi). Their Spectacle Orders then offer "Send to Accra lab" (App\Services\Optical\BranchLabService).
     */
    public function toggleLab(int $id): void
    {
        $clinic = $this->context()->requireClinic();
        abort_unless(\App\Services\LicenseService::has(\App\Support\Feature::OPTICAL), 403);
        $branch = $clinic->branches()->whereKey($id)->firstOrFail();
        if (! $branch->is_lab && ! $branch->is_active) {
            $this->dispatch('notify', type: 'error', message: 'Enable the branch first.');
            return;
        }
        $open = $branch->is_lab ? \App\Models\LensOrder::withoutGlobalScope('branch')->where('lab_branch_id', $branch->id)
            ->whereIn('branch_lab_status', ['sent', 'bench'])->whereNotIn('status', ['Cancelled', 'Collected'])->count() : 0;
        if ($open) {
            $this->dispatch('notify', type: 'error', message: "{$branch->name} still has {$open} ".\Illuminate\Support\Str::plural('job', $open).' from other branches. Send them back first.');
            return;
        }
        $branch->update(['is_lab' => ! $branch->is_lab]);
        \App\Models\AuditTrail::record('branch.lab_'.($branch->is_lab ? 'on' : 'off'), $branch->name.($branch->is_lab ? ' glazes for the other branches' : ' no longer glazes for the other branches'), $branch);
        $this->dispatch('notify', type: 'success', message: $branch->is_lab
            ? "{$branch->name} now makes glasses for your other branches. They see \"Send to {$branch->name} lab\" on Spectacle Orders."
            : "{$branch->name} no longer takes glasses from other branches.");
    }

    public function render()
    {
        $clinic = $this->context()->requireClinic();
        $allowance = app(SubscriptionService::class)->branchAllowance($clinic);
        return view('livewire.admin.branch-management-component', [
            'clinic' => $clinic,
            'branches' => $clinic->branches()->withCount('users')->orderByDesc('is_default')->orderBy('name')->get(),
            'allowance' => $allowance,
            'labSwitch' => \App\Services\LicenseService::has(\App\Support\Feature::OPTICAL) && $clinic->branches()->count() > 1,
        ])->layout('layouts.admin.admin-layout');
    }

    private function context(): TenantContext
    {
        return app(TenantContext::class)->ensureFor(auth()->user());
    }
}
