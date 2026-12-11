<?php

namespace App\Console\Commands;

use App\Models\RefundLog;
use App\Models\Sales;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * 11 Dec 2026: refunds made before that day did not touch the balance, so a refunded clinic bill
 * could still show on Outstanding Balances. For each clinic bill with a processed refund that still
 * has a balance: a fully refunded bill owes nothing; otherwise the balance comes down by the value
 * of the returned items (after the bill's discount), never below nothing and never into credit.
 * Each change is a 'returned_items' adjustment plus an audit entry. Shows the list; --apply makes it.
 */
class ClearRefundedBalancesCommand extends Command
{
    protected $signature = 'sales:clear-refunded-balances {--apply : Make the changes (otherwise only list them)}';

    protected $description = 'Clear balances still owed on clinic bills whose items were refunded';

    public function handle(): int
    {
        $sales = Sales::withoutGlobalScopes()->with(['items' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('business_line', 'clinic')
            ->whereRaw(Sales::PATIENT_BALANCE_SQL.' > 0')
            ->where(fn ($q) => $q->where('is_refunded', true)
                ->orWhereExists(fn ($e) => $e->from('refund_logs')->whereColumn('refund_logs.sale_id', 'sales.id')->where('refund_logs.status', RefundLog::STATUS_PROCESSED)))
            ->orderBy('id')->get();

        $rows = [];
        foreach ($sales as $sale) {
            $owed = $sale->remaining_balance;
            if ($sale->is_refunded) {
                $cut = $owed;
            } else {
                $allGross = max(0.01, (float) $sale->items->sum(fn ($item) => $item->is_on_hold
                    ? (int) $item->prescribed_quantity * (float) $item->selling_price : (float) $item->subtotal));
                $returnedGross = (float) $sale->items->sum(fn ($item) => (int) $item->dispensed_quantity > 0
                    ? (float) $item->subtotal * min((int) $item->refunded_quantity, (int) $item->dispensed_quantity) / (int) $item->dispensed_quantity : 0);
                $returned = $returnedGross - (float) $sale->discount_amount * ($returnedGross / $allGross);
                // Already taken off the bill by a refund made since 11 Dec.
                $returned -= (float) DB::table('sale_adjustments')->where('sale_id', $sale->id)->where('type', 'returned_items')->sum('amount');
                $cut = round(min($owed, max(0, $returned)), 2);
            }
            if ($cut <= 0.004) continue;
            $rows[] = [$sale, $cut];
        }

        $this->table(['Clinic', 'Sale', 'Total', 'Paid', 'Owed now', 'Comes off', 'Owed after', 'Fully refunded'],
            array_map(fn ($row) => [$row[0]->clinic_id, $row[0]->transaction_id, number_format((float) $row[0]->total_amount, 2), number_format((float) $row[0]->amount_paid, 2),
                number_format($row[0]->remaining_balance, 2), number_format($row[1], 2), number_format($row[0]->remaining_balance - $row[1], 2), $row[0]->is_refunded ? 'yes' : 'no'], $rows));

        if (!$this->option('apply')) {
            $this->info(count($rows).' bill(s) would change. Run with --apply to clear them.');

            return self::SUCCESS;
        }

        $context = app(\App\Support\Tenancy\TenantContext::class);
        $done = 0;
        foreach ($rows as [$sale, $cut]) {
            // A console run has no clinic or branch: work as the bill's own branch (its adjustment and
            // audit entry belong there), under a member of its staff.
            $branch = \App\Models\Branch::withoutGlobalScopes()->find($sale->branch_id);
            $user = $branch ? ($branch->users()->wherePivot('status', 'active')->orderBy('users.id')->first() ?? \App\Models\User::find($sale->user_id)) : null;
            if (!$branch || !$user) {
                $this->warn("{$sale->transaction_id}: its branch or staff could not be found; left as it is.");
                continue;
            }
            $context->set($user, $branch->clinic, $branch, [$branch->id]);
            try {
                DB::transaction(function () use ($sale, $cut) {
                    $locked = Sales::withoutGlobalScopes()->lockForUpdate()->findOrFail($sale->id);
                    $locked->lowerBalanceForReturns(max(0, $locked->remaining_balance - $cut), 'refunded items no longer owed (clean-up of refunds before 11 Dec 2026)');
                });
                $done++;
            } finally {
                $context->clear();
            }
        }
        $this->info($done.' bill(s) cleared.');

        return self::SUCCESS;
    }
}
