<?php

namespace App\Support;

use App\Services\Reminders\AttentionItems;
use App\Support\Access\Access;
use App\Support\Access\Screens;

/**
 * Sidebar menus for the Tailwind clinic layout (layouts/clinic). Each entry is a link
 * ['label', 'route', 'icon', 'badge'?, 'active'?, 'activePath'?, 'activeWhen'?, 'show'?] or a group
 * ['label', 'icon', 'items' => [...]]. `active` is a routeIs() pattern (or list) when it differs
 * from the link's own route, `activePath` a request()->is() pattern, `activeWhen` a precomputed
 * answer; entries with 'show' => false are left out, and so are groups left empty.
 */
class ClinicNavigation
{
    /** A subscriber with staff attendance and nothing else: managers run it, staff see their own. */
    public static function attendanceOnly(): array
    {
        $user = auth()->user();
        $has = fn (string $feature) => \App\Services\LicenseService::has($feature);
        if (! Access::allows($user, 'attendance.manage')) {
            return [
                ...self::departmentAttendance(),
                ['label' => 'My attendance', 'route' => 'user.profile', 'icon' => 'fa-user-clock'],
                ['label' => 'Messages', 'route' => 'staff.messages', 'icon' => 'fa-envelope'],
            ];
        }

        return self::visible([
            ['label' => 'Attendance', 'route' => 'admin.attendance', 'icon' => 'fa-user-clock', 'active' => 'admin.attendance*'],
            ['label' => 'My profile', 'route' => 'user.profile', 'icon' => 'fa-user'],
            ['label' => 'Messages', 'route' => 'staff.messages', 'icon' => 'fa-envelope'],
            ['label' => 'Staff & Security', 'icon' => 'fa-users-cog', 'items' => [
                ['label' => 'Users', 'route' => 'admin.users'],
                ['label' => 'Login History', 'route' => 'admin.login-history', 'show' => $has(Feature::AUDIT_TRAIL)],
                ['label' => 'Audit Trail', 'route' => 'admin.audit-trail', 'show' => $has(Feature::AUDIT_TRAIL)],
            ]],
            ['label' => 'System', 'icon' => 'fa-cog', 'show' => Access::allows($user, 'settings.manage'), 'items' => [
                ['label' => 'Settings', 'route' => 'admin.settings', 'activePath' => 'admin/settings*'],
                ['label' => 'Branches', 'route' => 'admin.branches', 'activePath' => 'admin/branches*'],
                ['label' => 'License & Subscription', 'route' => 'admin.license'],
                ['label' => 'Subscription & Billing', 'route' => 'admin.subscription', 'activePath' => 'admin/subscription*',
                    'show' => app(\App\Services\ClinicAccessService::class)->hosted()],
            ]],
        ]);
    }

    /**
     * Sending spectacle orders to linked optical centres: the sent list once a link exists (or something
     * was sent), and the links page for owners and managers.
     */
    private static function opticalLinkLinks(bool $spectacles): array
    {
        if (! $spectacles) return [];
        $tabs = self::opticalTabs();
        if (! $tabs) return [];

        // One link for the three pages (they share a tab bar): it opens the first one this person has.
        return [[
            'label' => 'Optical Centres', 'route' => $tabs[0]['route'], 'badge' => array_sum(array_column($tabs, 'badge')),
            'active' => array_column(self::OPTICAL_TABS, 'route'),
        ]];
    }

    /** The pages for working with linked optical centres, in tab order. */
    private const OPTICAL_TABS = [
        'sent' => ['label' => 'Sent to Optical', 'route' => 'secretary.optical-sent'],
        'owed' => ['label' => 'Owed', 'route' => 'secretary.optical-owed'],
        'centres' => ['label' => 'Optical centres', 'route' => 'secretary.optical-centres'],
    ];

    /**
     * The optical-centre tabs this person sees, with their counts: Sent once a link exists (or something was
     * sent), Owed for owners and managers then, and the centres (linking) page for owners and managers.
     */
    public static function opticalTabs(): array
    {
        $user = auth()->user();
        if (! Access::allows($user, 'spectacles.manage')) return [];
        $links = app(\App\Services\OpticalLinks\OpticalLinkService::class);
        $clinicId = (int) app(\App\Support\Tenancy\TenantContext::class)->clinicId();
        $inUse = $clinicId && ($links->linksForSender($clinicId)->isNotEmpty() || \App\Models\OpticalOrderRequest::forSender($clinicId)->exists());
        $manage = $links->canManageLinks($user);

        $show = ['sent' => $inUse, 'owed' => $inUse && $manage, 'centres' => $manage];
        $badge = [
            'sent' => $inUse ? \App\Services\OpticalLinks\OpticalLinkService::senderQueryCount() : 0,
            'owed' => $inUse && $manage ? \App\Models\OpticalLinkPayment::forSender($clinicId)->where('status', 'disputed')->count() : 0,
            'centres' => 0,
        ];

        return collect(self::OPTICAL_TABS)->filter(fn ($tab, $key) => $show[$key])
            ->map(fn ($tab, $key) => $tab + ['badge' => (int) $badge[$key]])->values()->all();
    }

    /**
     * The one clinic sidebar (best practice: the menu follows permissions, not roles). Every page lives in
     * one place below, and each person sees the links they can open: give a Secretary "Stock receiving"
     * and Clinical Inventory › Stock Receiving appears for her, where a Manager finds it too.
     *
     * Owners and Managers (dashboard.view) have enough links to need the Administration / Clinical
     * workspace split, so they see one area at a time; everyone else sees all of theirs together.
     * The `$name` the layouts pass ('reception', 'doctor', 'admin') is no longer used.
     */
    public static function menu(?string $name = null): array
    {
        if (OpticalMode::attendanceOnly()) {
            return self::attendanceOnly();
        }
        if (! Access::allows(auth()->user(), 'dashboard.view')) {
            return self::shared(null);
        }
        $workspace = NavigationWorkspace::current();

        return $workspace === 'optical' ? self::opticalWorkspace() : self::shared($workspace);
    }

    /** Every clinic link this person has, in every area: the Users → Access preview. */
    public static function everything(): array
    {
        return OpticalMode::attendanceOnly() ? self::attendanceOnly() : self::shared(null);
    }

    /** Where someone without the business dashboard starts: the doctor's queue, the front desk or the till. */
    public static function deskStart(): ?string
    {
        $user = auth()->user();

        return match (true) {
            Access::allows($user, 'clinical.queue') => 'doctor.dashboard',
            Access::allows($user, 'patients.view') => 'secretary.dashboard',
            Access::allows($user, 'pos.sell') => 'cashier.dashboard',
            default => null,
        };
    }

    /** The optical pages, for Owners and Managers on an optical page in the clinic layout. */
    private static function opticalWorkspace(): array
    {
        $links = [];
        foreach (OpticalNavigation::links() as [$route, $label, $icon]) {
            $links[] = ['label' => $label, 'route' => $route, 'icon' => $icon, 'show' => OpticalNavigation::allowed($route), 'activeWhen' => OpticalNavigation::active($route)];
        }
        // Patient recall is for clinic consultations, so not listed here.
        $links[] = ['label' => 'Communications', 'icon' => 'fa-comments', 'items' => array_values(array_filter(self::communicationLinks(), fn ($link) => $link['route'] !== 'admin.patient-recall'))];

        return self::visible($links);
    }

    private static function communicationLinks(): array
    {
        return array_map(fn ($link) => ['label' => $link[1], 'route' => $link[0], 'icon' => self::iconName($link[2])],
            CommunicationsNavigation::links());
    }

    /**
     * @param  string|null  $only  'administration' or 'clinical' to show one workspace (Owners and Managers), null for all
     */
    private static function shared(?string $only): array
    {
        $user = auth()->user();
        $manager = Access::allows($user, 'dashboard.view');
        $area = fn (string $name) => $only === null || $only === $name;
        // Page links are filtered by the screen map in visible(); only plan features are decided here.
        $has = fn (string $feature) => \App\Services\LicenseService::has($feature);
        $kept = fn (string $feature) => $has($feature) || \App\Support\PlanLeftovers::has($feature);
        $counts = app(AttentionItems::class)->counts('clinic');
        $menu = [];

        // Start pages.
        if ($manager) {
            if ($area('administration')) {
                $menu[] = ['label' => $has(Feature::BUSINESS_OVERVIEW) ? 'Business Overview' : 'Dashboard', 'route' => 'admin.dashboard', 'icon' => 'fa-tachometer-alt'];
            }
            if ($area('clinical')) {
                $menu[] = ['label' => 'Clinical Task Center', 'route' => 'admin.clinical-task-center', 'icon' => 'fa-clipboard-check'];
            }
        } elseif ($start = self::deskStart()) {
            $menu[] = ['label' => 'Dashboard', 'route' => $start, 'icon' => 'fa-tachometer-alt'];
        }
        $menu = [...$menu, ...self::departmentAttendance()];

        if ($area('clinical')) {
            $menu[] = ['label' => 'Needs Attention', 'route' => 'attention', 'icon' => 'fa-bell', 'badge' => $counts['total'] ?? 0, 'active' => 'attention*', 'show' => $has(Feature::NEEDS_ATTENTION)];
            $menu[] = ['label' => 'Patients', 'icon' => 'fa-users', 'items' => [
                ['label' => 'Registry Hub', 'route' => 'secretary.patients'],
                ['label' => 'Appointments', 'route' => 'secretary.appointments', 'badge' => $counts['appointments'] ?? 0, 'show' => $kept(Feature::APPOINTMENTS)],
            ]];
            $menu[] = ['label' => 'Front Desk', 'icon' => 'fa-clipboard-check', 'items' => [
                ['label' => 'Patient Clearance', 'route' => 'secretary.patient-clearance'],
                ['label' => 'Spectacles', 'route' => 'secretary.spectacles', 'badge' => $counts['orders'] ?? 0, 'show' => $has(Feature::SPECTACLE_ORDERS)],
                ...self::opticalLinkLinks($has(Feature::SPECTACLE_ORDERS)),
                ['label' => 'Diagnostic Scans', 'route' => 'frontdesk.scans', 'show' => $has(Feature::DIAGNOSTIC_SCANS)],
            ]];
            $menu[] = ['label' => 'Sales & Billing', 'icon' => 'fa-cash-register', 'items' => [
                ['label' => 'Point of Sale', 'route' => 'cashier.seller-desk'],
                ['label' => 'Sales Records', 'route' => 'cashier.sales-records', 'active' => ['cashier.sales-records', 'admin.sales-records', 'admin.sales-records.previous']],
                ['label' => 'Outstanding Balances', 'route' => 'cashier.outstanding-balances', 'active' => 'cashier.outstanding-balances*', 'show' => $kept(Feature::OUTSTANDING_BALANCES)],
                ['label' => 'Day Close', 'route' => 'admin.day-close', 'show' => $has(Feature::CASH_BOOK)],
            ]];
            $menu[] = ['label' => 'Clinical', 'icon' => 'fa-stethoscope', 'items' => [
                ['label' => 'Patient Queue', 'route' => 'doctor.patient-awaiting', 'active' => ['doctor.patient-awaiting', 'doctor.patient-records']],
                ['label' => 'All Records', 'route' => 'doctor.all-records', 'active' => ['doctor.all-records', 'doctor.patient-timeline']],
                // Referral letters, medical reports and excuse duty letters.
                ['label' => 'Referrals', 'route' => 'doctor.referrals', 'show' => $has(Feature::REFERRALS)],
                ['label' => 'Diagnoses', 'route' => 'admin.diagnoses'],
                // Managers have it as their clinical start page (dropped here as a repeat).
                ['label' => 'Clinical Task Center', 'route' => 'admin.clinical-task-center'],
            ]];
            $menu[] = ['label' => 'Clinical Inventory', 'icon' => 'fa-boxes', 'items' => [
                ['label' => 'Categories', 'route' => 'admin.category'],
                ['label' => 'Products', 'route' => 'admin.product', 'active' => ['admin.product', 'admin.legacy-medication-names']],
                ['label' => 'Stock Receiving', 'route' => 'admin.stock-movements'],
                ['label' => 'Stock Transfers', 'route' => 'admin.stock-transfers', 'show' => $has(Feature::PURCHASING)],
                ['label' => 'Inventory Alerts', 'route' => 'admin.inventory-alerts', 'show' => $has(Feature::INVENTORY_ALERTS)],
                ['label' => 'Suppliers', 'route' => 'admin.suppliers', 'show' => $has(Feature::PURCHASING)],
                ['label' => 'Purchase Orders', 'route' => 'admin.purchase-orders', 'show' => $has(Feature::PURCHASING)],
            ]];
            $menu[] = ['label' => 'Insurance', 'icon' => 'fa-shield-alt', 'show' => $kept(Feature::INSURANCE), 'items' => [
                ['label' => 'Claims', 'route' => 'admin.insurance.claims', 'activePath' => 'admin/insurance/claims*'],
                ['label' => 'Insurers', 'route' => 'admin.insurance.insurers', 'activePath' => 'admin/insurance/insurers*'],
                ['label' => 'Receivables', 'route' => 'admin.insurance.receivables', 'activePath' => 'admin/insurance/receivables*'],
                ['label' => 'Insurer Payments', 'route' => 'admin.insurance.payments', 'activePath' => 'admin/insurance/payments*'],
            ]];
        }

        if ($area('administration')) {
            // An optical-only subscriber gets the optical pages that do the same job.
            $opticalOnly = OpticalMode::opticalOnly();
            $menu[] = ['label' => 'Finances', 'icon' => 'fa-chart-line', 'items' => [
                ['label' => FinanceStatements::hasBothLines() ? 'Clinic Sales Reports' : 'Sales Reports', 'route' => $opticalOnly ? 'optical.reports' : 'admin.reports',
                    'show' => $opticalOnly || $has(Feature::SALES_REPORTS) || $has(Feature::SALES_REPORTS_MONTH)],
                ['label' => 'Price Increases', 'route' => 'admin.price-increases', 'show' => ! $opticalOnly && $has(Feature::POS_PRICE_INCREASE)],
                ['label' => 'Sales Records', 'route' => $opticalOnly ? 'optical.sales' : 'cashier.sales-records', 'active' => $opticalOnly ? 'optical.sales' : ['cashier.sales-records', 'admin.sales-records', 'admin.sales-records.previous']],
                ['label' => $opticalOnly ? 'Profit & Loss' : 'Income Statement', 'route' => $opticalOnly ? 'optical.profit' : 'admin.income-statement', 'activePath' => $opticalOnly ? null : 'admin/income-statement*',
                    'show' => $opticalOnly || $has(Feature::ADVANCED_REPORTS)],
                ['label' => 'Combined Statement', 'route' => 'admin.combined-statement', 'show' => FinanceStatements::canViewCombined($user), 'activePath' => 'admin/combined-statement*'],
                ['label' => 'Expenses', 'route' => $opticalOnly ? 'optical.expenses' : 'admin.expenses', 'activePath' => $opticalOnly ? null : 'admin/expenses*',
                    'show' => $opticalOnly || $has(Feature::EXPENSE_TRACKING)],
                ['label' => 'Daily Cash Summary', 'route' => 'admin.daily-cash-summary', 'show' => ! $opticalOnly, 'activePath' => 'admin/daily-cash-summary*'],
                ['label' => 'Cash Book', 'route' => 'admin.cash-book', 'show' => ! $opticalOnly && $has(Feature::CASH_BOOK)],
                ['label' => 'Day Close', 'route' => 'admin.day-close', 'show' => ! $opticalOnly && $has(Feature::CASH_BOOK)],
                ['label' => 'Outstanding Balances', 'route' => 'cashier.outstanding-balances', 'show' => ! $opticalOnly && ($has(Feature::OUTSTANDING_BALANCES) || \App\Support\PlanLeftovers::has(Feature::OUTSTANDING_BALANCES)), 'active' => 'cashier.outstanding-balances*'],
                ['label' => 'Lens Outstanding PDF', 'route' => 'admin.lens-outstanding-report', 'show' => $has(Feature::SPECTACLES_PRO)],
                ['label' => 'Quotations', 'route' => 'admin.quotations', 'show' => ! $opticalOnly && $has(Feature::QUOTATIONS)],
                ['label' => 'Patient Ledger', 'route' => 'admin.patient-ledger', 'show' => ! $opticalOnly && $has(Feature::PATIENT_LEDGER)],
                // Without approvals, requests apply at once; the page still handles password resets.
                ['label' => 'Approvals', 'route' => 'admin.approvals', 'badge' => ApprovalCounts::total(), 'activePath' => 'admin/approvals*',
                    'show' => $has(Feature::APPROVALS) || ApprovalCounts::total() > 0],
            ]];
        }

        // Communications: each link only for those who can open it.
        $menu[] = ['label' => 'Communications', 'icon' => 'fa-comments', 'items' => self::communicationLinks()];

        if ($area('administration')) {
            $menu[] = ['label' => 'Staff & Security', 'icon' => 'fa-users-cog', 'items' => [
                ['label' => 'Users', 'route' => 'admin.users'],
                ['label' => 'What each role can do', 'route' => 'admin.roles-permissions', 'show' => $has(Feature::CUSTOM_ROLES)],
                // The attendance page checks its own scope (department heads see theirs via the link above).
                ['label' => 'Attendance', 'route' => 'admin.attendance', 'active' => 'admin.attendance*', 'can' => 'attendance.manage', 'show' => $has(Feature::ATTENDANCE)],
                ['label' => 'Login History', 'route' => 'admin.login-history', 'show' => $has(Feature::AUDIT_TRAIL)],
                ['label' => 'Audit Trail', 'route' => 'admin.audit-trail', 'show' => $has(Feature::AUDIT_TRAIL)],
            ]];
            $menu[] = ['label' => 'System', 'icon' => 'fa-cog', 'items' => [
                ['label' => 'Settings', 'route' => 'admin.settings', 'activePath' => 'admin/settings*'],
                ['label' => 'Backups', 'route' => 'admin.backups', 'show' => $has(Feature::MANUAL_BACKUP) || $has(Feature::SCHEDULED_BACKUPS)],
                ['label' => 'Branches', 'route' => 'admin.branches', 'activePath' => 'admin/branches*'],
                ['label' => 'Offline Health', 'route' => 'admin.offline-health'],
                ['label' => 'License & Subscription', 'route' => 'admin.license'],
                ['label' => 'Subscription & Billing', 'route' => 'admin.subscription', 'activePath' => 'admin/subscription*',
                    'show' => app(\App\Services\ClinicAccessService::class)->hosted()],
            ]];
        }

        return self::withoutRepeats(self::visible($menu));
    }

    /** A page listed in two areas (Sales Records at the till and in Finances) shows once, in the first. */
    private static function withoutRepeats(array $menu): array
    {
        $seen = [];
        $out = [];
        foreach ($menu as $item) {
            if (isset($item['items'])) {
                $item['items'] = array_values(array_filter($item['items'], function ($link) use (&$seen) {
                    if (isset($seen[$link['route']])) return false;
                    return $seen[$link['route']] = true;
                }));
                if (! $item['items']) continue;
            } elseif (isset($item['route'])) {
                if (isset($seen[$item['route']])) continue;
                $seen[$item['route']] = true;
            }
            $out[] = $item;
        }

        return $out;
    }

    /** For the head of a department who is not a manager: the link to their department's attendance. */
    private static function departmentAttendance(): array
    {
        $user = auth()->user();
        if (! $user || Access::allows($user, 'attendance.manage') || ! \App\Services\LicenseService::has(Feature::ATTENDANCE)
            || ! \App\Support\AttendanceScope::headed($user)) {
            return [];
        }

        return [
            ['label' => 'Department attendance', 'route' => 'admin.attendance', 'icon' => 'fa-user-clock', 'active' => 'admin.attendance'],
            ...(\App\Services\LicenseService::has(Feature::ATTENDANCE_SHIFTS) && \App\Models\AttendanceShift::query()->exists()
                ? [['label' => 'Roster', 'route' => 'admin.attendance.roster-page', 'icon' => 'fa-table', 'active' => 'admin.attendance.roster-page']] : []),
        ];
    }

    /**
     * Drops hidden links, links to pages the person can't open (the same screen map the routes use,
     * so the menu and the pages always agree) and groups left empty.
     */
    private static function visible(array $menu): array
    {
        $out = [];
        foreach ($menu as $item) {
            if (($item['show'] ?? true) === false) {
                continue;
            }
            if (isset($item['route']) && Screens::permissionsFor($item['route']) !== null
                && ! Access::allowsRoute(auth()->user(), $item['route'])) {
                continue;
            }
            // Pages outside the screen map that still belong to one permission.
            if (isset($item['can']) && ! Access::allows(auth()->user(), $item['can'])) {
                continue;
            }
            if (isset($item['items'])) {
                $item['items'] = self::visible($item['items']);
                if (! $item['items']) {
                    continue;
                }
            }
            $out[] = $item;
        }

        return $out;
    }

    /** 'far fa-envelope' -> 'fa-envelope' (the sidebar adds the style prefix). */
    private static function iconName(string $icon): string
    {
        return collect(explode(' ', $icon))->first(fn ($part) => str_starts_with($part, 'fa-') && $part !== 'fa-fw') ?? 'fa-circle';
    }

    /**
     * Layout for pages every role shares (profile, messages, Needs Attention…): the clinic layout
     * with the person's own menu. Returns [view, data] for Livewire's ->layout().
     */
    public static function sharedLayout(): array
    {
        $user = auth()->user();
        if (Access::allows($user, 'dashboard.view')) {
            return ['layouts.clinic', ['menu' => 'admin']];
        }

        return ['layouts.clinic', ['menu' => Access::allows($user, 'clinical.queue') && ! Access::allows($user, 'patients.view') ? 'doctor' : 'reception']];
    }

    public static function isActive(array $item): bool
    {
        if (isset($item['items'])) {
            return collect($item['items'])->contains(fn ($child) => self::isActive($child));
        }

        if (array_key_exists('activeWhen', $item)) {
            return (bool) $item['activeWhen'];
        }
        if (! empty($item['activePath']) && request()->is($item['activePath'])) {
            return true;
        }

        return request()->routeIs($item['active'] ?? $item['route']);
    }
}
