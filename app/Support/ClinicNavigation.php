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
    public static function menu(string $name): array
    {
        if (OpticalMode::attendanceOnly()) {
            return self::attendanceOnly();
        }

        return match ($name) {
            'reception' => self::reception(),
            'doctor' => self::doctor(),
            'admin' => self::admin(),
            default => [],
        };
    }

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

    /** Reception and cashier desk. */
    public static function reception(): array
    {
        $counts = app(AttentionItems::class)->counts('clinic');
        $has = fn (string $feature) => \App\Services\LicenseService::has($feature);
        // Registration, appointments, clearance and spectacles are the front desk's; a cashier has the till side only.
        $desk = Access::allows(auth()->user(), 'patients.view');

        return self::visible([
            ['label' => 'Dashboard', 'route' => $desk ? 'secretary.dashboard' : 'cashier.dashboard', 'icon' => 'fa-tachometer-alt'],
            ...self::departmentAttendance(),
            ['label' => 'Needs Attention', 'route' => 'attention', 'icon' => 'fa-bell', 'badge' => $counts['total'] ?? 0, 'show' => $has(Feature::NEEDS_ATTENTION)],
            ['label' => 'Patients', 'icon' => 'fa-users', 'show' => $desk, 'items' => [
                ['label' => 'Registry Hub', 'route' => 'secretary.patients'],
                ['label' => 'Appointments', 'route' => 'secretary.appointments', 'badge' => $counts['appointments'] ?? 0, 'show' => $has(Feature::APPOINTMENTS) || \App\Support\PlanLeftovers::has(Feature::APPOINTMENTS)],
            ]],
            ['label' => 'Clearance & Spectacles', 'icon' => 'fa-clipboard-check', 'show' => $desk, 'items' => [
                ['label' => 'Patient Clearance', 'route' => 'secretary.patient-clearance'],
                ['label' => 'Spectacles', 'route' => 'secretary.spectacles', 'badge' => $counts['orders'] ?? 0, 'show' => $has(Feature::SPECTACLE_ORDERS)],
                ...self::opticalLinkLinks($has(Feature::SPECTACLE_ORDERS)),
            ]],
            ['label' => 'Sales & Billing', 'icon' => 'fa-cash-register', 'items' => [
                ['label' => 'Point of Sale', 'route' => 'cashier.seller-desk'],
                ['label' => 'Sales Records', 'route' => 'cashier.sales-records'],
                ['label' => 'Outstanding Balances', 'route' => 'cashier.outstanding-balances', 'active' => 'cashier.outstanding-balances*', 'show' => $has(Feature::OUTSTANDING_BALANCES) || \App\Support\PlanLeftovers::has(Feature::OUTSTANDING_BALANCES)],
                ['label' => 'Day Close', 'route' => 'admin.day-close', 'show' => $has(Feature::CASH_BOOK)],
                ['label' => 'Diagnostic Scans', 'route' => 'frontdesk.scans', 'show' => $has(Feature::DIAGNOSTIC_SCANS)],
            ]],
        ]);
    }

    /** Doctors. */
    public static function doctor(): array
    {
        $counts = app(AttentionItems::class)->counts('clinic');
        $has = fn (string $feature) => \App\Services\LicenseService::has($feature);

        return self::visible([
            ['label' => 'Dashboard', 'route' => 'doctor.dashboard', 'icon' => 'fa-tachometer-alt'],
            ...self::departmentAttendance(),
            ['label' => 'Needs Attention', 'route' => 'attention', 'icon' => 'fa-bell', 'badge' => $counts['total'] ?? 0, 'active' => 'attention*', 'show' => $has(Feature::NEEDS_ATTENTION)],
            ['label' => 'Clinical', 'icon' => 'fa-stethoscope', 'items' => [
                ['label' => 'Patient Queue', 'route' => 'doctor.patient-awaiting', 'active' => ['doctor.patient-awaiting', 'doctor.patient-records']],
                ['label' => 'All Records', 'route' => 'doctor.all-records', 'active' => ['doctor.all-records', 'doctor.patient-timeline']],
                ['label' => 'Referrals', 'route' => 'doctor.referrals', 'show' => $has(Feature::REFERRALS)],
            ]],
        ]);
    }

    /** Super Admins and Managers, by navigation workspace (administration, clinical or optical). */
    public static function admin(): array
    {
        $workspace = NavigationWorkspace::current();
        $user = auth()->user();
        // Page links are filtered by the screen map in visible(); only feature and group choices stay here.
        $has = fn (string $feature) => \App\Services\LicenseService::has($feature);
        $communications = array_map(fn ($link) => ['label' => $link[1], 'route' => $link[0], 'icon' => self::iconName($link[2])],
            CommunicationsNavigation::links());

        if ($workspace === 'optical') {
            $links = [];
            foreach (OpticalNavigation::links() as [$route, $label, $icon]) {
                $links[] = ['label' => $label, 'route' => $route, 'icon' => $icon, 'show' => OpticalNavigation::allowed($route), 'activeWhen' => OpticalNavigation::active($route)];
            }
            // Patient recall is for clinic consultations, so not listed here.
            $links[] = ['label' => 'Communications', 'icon' => 'fa-comments', 'items' => array_values(array_filter($communications, fn ($link) => $link['route'] !== 'admin.patient-recall'))];

            return self::visible($links);
        }

        $counts = app(AttentionItems::class)->counts('clinic');
        $menu = [];
        if ($workspace === 'administration') {
            $menu[] = ['label' => $has(Feature::BUSINESS_OVERVIEW) ? 'Business Overview' : 'Dashboard', 'route' => 'admin.dashboard', 'icon' => 'fa-tachometer-alt'];
        } else {
            $menu[] = ['label' => 'Clinical Task Center', 'route' => 'admin.clinical-task-center', 'icon' => 'fa-clipboard-check'];
            $menu[] = ['label' => 'Patients', 'route' => 'secretary.patients', 'icon' => 'fa-users'];
            $menu[] = ['label' => 'Needs Attention', 'route' => 'attention', 'icon' => 'fa-bell', 'badge' => $counts['total'] ?? 0, 'show' => $has(Feature::NEEDS_ATTENTION)];
            $menu[] = ['label' => 'Appointments', 'route' => 'secretary.appointments', 'icon' => 'fa-calendar-alt', 'badge' => $counts['appointments'] ?? 0, 'show' => $has(Feature::APPOINTMENTS) || \App\Support\PlanLeftovers::has(Feature::APPOINTMENTS)];
        }

        if ($workspace === 'clinical') {
            // The reception desk: admins keep this menu on reception pages, so they need the links too.
            $menu[] = ['label' => 'Front Desk', 'icon' => 'fa-cash-register', 'items' => [
                ['label' => 'Patient Clearance', 'route' => 'secretary.patient-clearance'],
                ['label' => 'Spectacles', 'route' => 'secretary.spectacles', 'badge' => $counts['orders'] ?? 0, 'show' => $has(Feature::SPECTACLE_ORDERS)],
                ...self::opticalLinkLinks($has(Feature::SPECTACLE_ORDERS)),
                ['label' => 'Point of Sale', 'route' => 'cashier.seller-desk'],
                ['label' => 'Sales Records', 'route' => 'cashier.sales-records', 'active' => ['cashier.sales-records', 'admin.sales-records', 'admin.sales-records.previous']],
                ['label' => 'Outstanding Balances', 'route' => 'cashier.outstanding-balances', 'active' => 'cashier.outstanding-balances*', 'show' => $has(Feature::OUTSTANDING_BALANCES) || \App\Support\PlanLeftovers::has(Feature::OUTSTANDING_BALANCES)],
                ['label' => 'Diagnostic Scans', 'route' => 'frontdesk.scans', 'show' => $has(Feature::DIAGNOSTIC_SCANS)],
            ]];
            $menu[] = ['label' => 'Clinical', 'icon' => 'fa-stethoscope', 'items' => [
                ['label' => 'Patients Awaiting', 'route' => 'doctor.patient-awaiting', 'active' => ['doctor.patient-awaiting', 'doctor.patient-records']],
                ['label' => 'All Records', 'route' => 'doctor.all-records', 'active' => ['doctor.all-records', 'doctor.patient-timeline']],
                // Referral letters, medical reports and excuse duty letters (the same page doctors use).
                ['label' => 'Referrals', 'route' => 'doctor.referrals', 'show' => $has(Feature::REFERRALS)],
                ['label' => 'Diagnoses', 'route' => 'admin.diagnoses'],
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
        }

        if ($workspace === 'administration') {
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

        if ($workspace === 'clinical' && ($has(Feature::INSURANCE) || \App\Support\PlanLeftovers::has(Feature::INSURANCE))) {
            $menu[] = ['label' => 'Insurance', 'icon' => 'fa-shield-alt', 'items' => [
                ['label' => 'Claims', 'route' => 'admin.insurance.claims', 'activePath' => 'admin/insurance/claims*'],
                ['label' => 'Insurers', 'route' => 'admin.insurance.insurers', 'activePath' => 'admin/insurance/insurers*'],
                ['label' => 'Receivables', 'route' => 'admin.insurance.receivables', 'activePath' => 'admin/insurance/receivables*'],
                ['label' => 'Insurer Payments', 'route' => 'admin.insurance.payments', 'activePath' => 'admin/insurance/payments*'],
            ]];
        }

        // Communications: each link only for those who can open it.
        $menu[] = ['label' => 'Communications', 'icon' => 'fa-comments', 'items' => $communications];

        if ($workspace === 'administration') {
            $menu[] = ['label' => 'Staff & Security', 'icon' => 'fa-users-cog', 'items' => [
                ['label' => 'Users', 'route' => 'admin.users'],
                ['label' => 'What each role can do', 'route' => 'admin.roles-permissions', 'show' => $has(Feature::CUSTOM_ROLES)],
                ['label' => 'Attendance', 'route' => 'admin.attendance', 'active' => 'admin.attendance*', 'show' => \App\Services\LicenseService::has(Feature::ATTENDANCE)],
                ['label' => 'Login History', 'route' => 'admin.login-history', 'show' => $has(Feature::AUDIT_TRAIL)],
                ['label' => 'Audit Trail', 'route' => 'admin.audit-trail', 'show' => $has(Feature::AUDIT_TRAIL)],
            ]];
            $menu[] = ['label' => 'System', 'icon' => 'fa-cog', 'show' => Access::allows($user, 'settings.manage'), 'items' => [
                ['label' => 'Settings', 'route' => 'admin.settings', 'activePath' => 'admin/settings*'],
                ['label' => 'Backups', 'route' => 'admin.backups', 'show' => $has(Feature::MANUAL_BACKUP) || $has(Feature::SCHEDULED_BACKUPS)],
                ['label' => 'Branches', 'route' => 'admin.branches', 'activePath' => 'admin/branches*'],
                ['label' => 'Offline Health', 'route' => 'admin.offline-health'],
                ['label' => 'License & Subscription', 'route' => 'admin.license'],
                ['label' => 'Subscription & Billing', 'route' => 'admin.subscription', 'activePath' => 'admin/subscription*',
                    'show' => app(\App\Services\ClinicAccessService::class)->hosted()],
            ]];
        }

        return self::visible($menu);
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
