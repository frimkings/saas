<?php

namespace App\Services\Scans;

use App\Models\ScanCommission;
use App\Models\ScanOrder;
use App\Models\ScanOrderItem;
use App\Models\ScanPartnerClinic;
use App\Models\Sales;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Referral and scan reports for a run of days. An order counts on the day it was registered;
 * cancelled orders are left out. "Billed" is what was charged, "Paid" what has come in on those
 * bills, "Commission" what referrers earned on them (corrections included, voids not).
 */
class ScanReports
{
    public const DORMANT_DAYS = 60;

    public function for(CarbonInterface $from, CarbonInterface $to): array
    {
        $orders = ScanOrder::with(['patient:id,name,pxnumber,contact', 'partner:id,name,code', 'partnerDoctor:id,name', 'orderedBy:id,name', 'items:id,scan_order_id,scan_name,eye,quantity,line_total'])
            ->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get();
        $sales = Sales::withoutGlobalScope('branch')->whereIn('id', $orders->pluck('sale_id')->filter())->get(['id', 'amount_paid', 'insurer_amount'])->keyBy('id');
        $paid = $sales->map->amount_paid;
        $received = \App\Models\InsuranceClaim::withoutGlobalScope('branch')->whereIn('sale_id', $sales->keys())->pluck('amount_received', 'sale_id');
        $commission = ScanCommission::whereIn('scan_order_id', $orders->pluck('id'))->where('status', '!=', 'void')
            ->selectRaw('scan_order_id, SUM(amount) as amount')->groupBy('scan_order_id')->pluck('amount', 'scan_order_id');

        $row = fn (Collection $group) => [
            'orders' => $group->count(),
            'patients' => $group->pluck('patient_id')->unique()->count(),
            'scans' => (int) $group->sum(fn ($order) => $order->items->sum('quantity')),
            'billed' => round((float) $group->whereNotNull('sale_id')->sum('total_amount'), 2),
            'paid' => round((float) $group->sum(fn ($order) => (float) ($paid[$order->sale_id] ?? 0)), 2),
            'commission' => round((float) $group->sum(fn ($order) => (float) ($commission[$order->id] ?? 0)), 2),
            // Billed to insurers, and what they have paid of it so far.
            'insurer' => round((float) $group->sum(fn ($order) => (float) ($sales[$order->sale_id]->insurer_amount ?? 0)), 2),
            'insurer_received' => round((float) $group->sum(fn ($order) => (float) ($received[$order->sale_id] ?? 0)), 2),
        ];

        $partners = $orders->where('source', 'partner')->groupBy('scan_partner_clinic_id')
            ->map(fn ($group) => ['name' => $group->first()->partner?->name ?? 'Partner clinic', 'code' => $group->first()->partner?->code] + $row($group))
            ->sortByDesc('orders')->values();

        // Every referred patient by name and phone, under the clinic that sent them.
        $referred = $orders->where('source', 'partner')->sortBy([fn ($a, $b) => strcasecmp($a->partner?->name ?? '', $b->partner?->name ?? ''), fn ($a, $b) => $a->created_at <=> $b->created_at, fn ($a, $b) => $a->id <=> $b->id])
            ->map(fn ($order) => [
                'partner' => $order->partner?->name ?? 'Partner clinic', 'doctor' => $order->partnerDoctor?->name, 'date' => $order->created_at, 'order' => $order->order_number,
                'patient' => $order->patient?->name ?? 'Removed patient', 'number' => $order->patient?->pxnumber, 'phone' => $order->patient?->contact,
                'scans' => $order->items->map->label()->implode(', '), 'stage' => ScanOrder::STATUSES[$order->status] ?? $order->status,
                'billed' => $order->sale_id ? round((float) $order->total_amount, 2) : 0.0, 'paid' => round((float) ($paid[$order->sale_id] ?? 0), 2),
            ])->values();

        $sources = collect(ScanOrder::SOURCES)->map(fn ($label, $key) => ['label' => $label] + $row($orders->where('source', $key)));

        // Billed scans only: an order not yet billed is not done, and not charged.
        $scans = $orders->whereNotNull('sale_id')->flatMap(fn ($order) => $order->items->map(fn ($item) => ['name' => $item->scan_name, 'source' => $order->source, 'quantity' => (int) $item->quantity, 'amount' => (float) $item->line_total * ($order->items->sum('line_total') > 0 ? (float) $order->total_amount / (float) $order->items->sum('line_total') : 1)])) // after any discount
            ->groupBy('name')->map(fn ($lines, $name) => [
                'name' => $name, 'count' => $lines->sum('quantity'), 'amount' => round($lines->sum('amount'), 2),
                'partner' => $lines->where('source', 'partner')->sum('quantity'), 'internal' => $lines->where('source', 'internal')->sum('quantity'), 'self' => $lines->where('source', 'self')->sum('quantity'),
            ])->sortByDesc('count')->values();

        $doctors = $orders->filter(fn ($order) => $order->source === 'internal' ? $order->ordered_by : $order->scan_partner_doctor_id)
            ->groupBy(fn ($order) => $order->source === 'internal' ? 'u'.$order->ordered_by : 'p'.$order->scan_partner_doctor_id)
            ->map(fn ($group) => [
                'name' => $group->first()->source === 'internal' ? ($group->first()->orderedBy?->name ?? 'Doctor') : ($group->first()->partnerDoctor?->name ?? 'Doctor'),
                'where' => $group->first()->source === 'internal' ? 'Our doctor' : ($group->first()->partner?->name ?? 'Partner clinic'),
                'orders' => $group->count(), 'billed' => round((float) $group->whereNotNull('sale_id')->sum('total_amount'), 2),
            ])->sortByDesc('orders')->take(10)->values();

        $hours = fn ($pairs) => $pairs->isEmpty() ? null : round($pairs->avg() / 60, 1);
        $turnaround = [
            'to_report' => $hours($orders->filter(fn ($order) => $order->checked_out_at && $order->reported_at)->map(fn ($order) => $order->checked_out_at->diffInMinutes($order->reported_at))),
            'to_send' => $hours($orders->filter(fn ($order) => $order->reported_at && $order->results_sent_at)->map(fn ($order) => $order->reported_at->diffInMinutes($order->results_sent_at))),
            'reported' => $orders->whereNotNull('reported_at')->count(),
            'sent' => $orders->whereNotNull('results_sent_at')->count(),
        ];

        return ['totals' => $row($orders), 'partners' => $partners, 'referred' => $referred, 'sources' => $sources, 'scans' => $scans, 'doctors' => $doctors,
            'turnaround' => $turnaround, 'dormant' => $this->dormant()];
    }

    /** Active partners with no referral for DORMANT_DAYS days (or none ever, once they have been listed that long). */
    public function dormant(): Collection
    {
        $since = now()->subDays(self::DORMANT_DAYS);
        $last = ScanOrder::withoutGlobalScope('branch')->where('source', 'partner')->where('status', '!=', 'cancelled')
            ->selectRaw('scan_partner_clinic_id, MAX(created_at) as last_at')->groupBy('scan_partner_clinic_id')->pluck('last_at', 'scan_partner_clinic_id');

        return ScanPartnerClinic::where('is_active', true)->orderBy('name')->get(['id', 'name', 'code', 'phone', 'created_at'])
            ->filter(fn ($partner) => isset($last[$partner->id]) ? \Illuminate\Support\Carbon::parse($last[$partner->id])->lt($since) : $partner->created_at->lt($since))
            ->map(fn ($partner) => ['name' => $partner->name, 'code' => $partner->code, 'phone' => $partner->phone,
                'last' => isset($last[$partner->id]) ? \Illuminate\Support\Carbon::parse($last[$partner->id]) : null])
            ->values();
    }

    public function csv(CarbonInterface $from, CarbonInterface $to, string $clinicName): StreamedResponse
    {
        $report = $this->for($from, $to);
        $name = 'scan-referrals-'.$from->format('Y-m-d').'-to-'.$to->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($report, $from, $to, $clinicName) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            $money = fn ($n) => number_format((float) $n, 2, '.', '');
            \App\Support\Csv::put($out, ['Diagnostic scan referrals', $from->format('d M Y').' to '.$to->format('d M Y'), $clinicName]);
            \App\Support\Csv::put($out, ['Orders counted on the day they were registered; cancelled orders left out. Amounts in '.\App\Models\Setting::currency().'.']);
            \App\Support\Csv::put($out, []);
            \App\Support\Csv::put($out, ['Referrals by partner clinic']);
            \App\Support\Csv::put($out, ['Code', 'Partner clinic', 'Orders', 'Patients', 'Scans', 'Billed', 'Paid', 'Commission', 'Kept by the clinic']);
            foreach ($report['partners'] as $p) {
                \App\Support\Csv::put($out, [$p['code'], $p['name'], $p['orders'], $p['patients'], $p['scans'], $money($p['billed']), $money($p['paid']), $money($p['commission']), $money($p['paid'] - $p['commission'])]);
            }
            \App\Support\Csv::put($out, []);
            // Names are typed by hand: a leading = + - @ must not run as a formula. Phones keep their leading 0.
            $safe = fn ($text) => preg_match('/^[=+\-@\t\r]/', (string) $text) ? "'".$text : (string) $text;
            $phone = fn ($text) => ($digits = preg_replace('/[^0-9+ ,\/()-]/', '', (string) $text)) === '' ? '' : '="'.$digits.'"';
            \App\Support\Csv::put($out, ['Patients referred by partner clinics']);
            \App\Support\Csv::put($out, ['Partner clinic', 'Date', 'Order', 'Patient', 'Patient number', 'Phone', 'Scans', 'Referring doctor', 'Stage', 'Billed', 'Paid']);
            foreach ($report['referred'] as $r) {
                \App\Support\Csv::put($out, [$safe($r['partner']), $r['date']->format('Y-m-d'), $r['order'], $safe($r['patient']), $r['number'], $phone($r['phone']), $safe($r['scans']), $safe($r['doctor']), $r['stage'], $money($r['billed']), $money($r['paid'])]);
            }
            \App\Support\Csv::put($out, []);
            \App\Support\Csv::put($out, ['By source']);
            \App\Support\Csv::put($out, ['Source', 'Orders', 'Patients', 'Scans', 'Billed', 'Paid by patients', 'Commission', 'Billed to insurers', 'Received from insurers']);
            foreach ($report['sources'] as $s) {
                \App\Support\Csv::put($out, [$s['label'], $s['orders'], $s['patients'], $s['scans'], $money($s['billed']), $money($s['paid']), $money($s['commission']), $money($s['insurer']), $money($s['insurer_received'])]);
            }
            $t = $report['totals'];
            \App\Support\Csv::put($out, ['All', $t['orders'], $t['patients'], $t['scans'], $money($t['billed']), $money($t['paid']), $money($t['commission']), $money($t['insurer']), $money($t['insurer_received'])]);
            \App\Support\Csv::put($out, []);
            \App\Support\Csv::put($out, ['By scan']);
            \App\Support\Csv::put($out, ['Scan (billed orders)', 'Scans', 'Billed', 'From partners', 'From our doctors', 'Self-referred']);
            foreach ($report['scans'] as $s) {
                \App\Support\Csv::put($out, [$s['name'], $s['count'], $money($s['amount']), $s['partner'], $s['internal'], $s['self']]);
            }
            fclose($out);
        }, $name, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
