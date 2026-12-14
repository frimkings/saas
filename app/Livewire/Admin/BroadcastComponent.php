<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\RequiresSuperAdmin;
use App\Models\Branch;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\SmsTemplate;
use App\Services\SmsService;
use App\Support\Messaging\ClinicLinks;
use App\Support\Messaging\SmsAvailability;
use App\Support\Messaging\SmsSegments;
use Livewire\Component;

/**
 * Communications → Broadcast: one message to a chosen group of patients (Christmas, a new
 * service, a screening day). Part of SMS campaigns; the route requires the feature.
 */
class BroadcastComponent extends Component
{
    use RequiresSuperAdmin;

    public string $message = '';
    /** What [OCCASION] becomes in this send, e.g. "Christmas". */
    public string $occasion = '';
    public string $broadcastFilter = 'all';
    public ?int $broadcastCustomMonths = null;
    public bool $broadcastConfirmStep = false;
    public int $broadcastRecipientCount = 0;
    /** Credits left when counted (null: the clinic's own gateway, no prepaid credits). */
    public ?int $broadcastCredits = null;
    public int $broadcastCreditsNeeded = 0;
    /** Patients in each fixed group, counted once when the page opens. */
    public array $groupCounts = [];

    private const SAMPLE_NAME = 'Ama Mensah';

    public function mount(): void
    {
        SmsTemplate::ensureDefaults();
        $this->message = (string) SmsTemplate::where('key', 'custom_broadcast')->value('message');
        foreach (['all', 'this_year', 'last_24_months'] as $group) {
            $this->groupCounts[$group] = $this->buildBroadcastQuery($group)->count();
        }
    }

    /** Swap the special characters that force the smaller, dearer SMS alphabet for plain ones. */
    public function useCheaperCharacters(): void
    {
        $this->message = strtr($this->message, SmsSegments::SWAPS);
        $this->occasion = strtr($this->occasion, SmsSegments::SWAPS);
        $this->broadcastConfirmStep = false;
    }

    public function updatedOccasion(): void
    {
        $this->broadcastConfirmStep = false;
    }

    public function updatedBroadcastCustomMonths(): void
    {
        $this->broadcastConfirmStep = false;
    }

    /**
     * What this send will cost, worked out the way it will really go: every recipient's own name and
     * branch details filled in and billed per SMS part. Also the sample preview and money-saving hints.
     *
     * @return array{recipients: int, total: int, min: int, max: int, credits: ?int, available: bool, reason: ?string, preview: string, sample: array, swappable: list<string>, swapSaves: int, cutHint: ?array}
     */
    public function costSummary(): array
    {
        $occasion = trim($this->occasion) !== '' ? trim($this->occasion) : '[OCCASION]';
        $text = (string) $this->message;
        $preview = SmsTemplate::fillMessage($text, ['[NAME]' => self::SAMPLE_NAME, '[OCCASION]' => $occasion]);
        $sample = SmsSegments::analyse($preview);

        $swappable = array_values(array_intersect($sample['special'], array_keys(SmsSegments::SWAPS)));
        $total = 0; $plainTotal = 0; $min = null; $max = 0; $recipients = 0;
        $customReady = $this->broadcastFilter !== 'custom' || (int) $this->broadcastCustomMonths >= 1;
        if (trim($text) !== '' && $customReady) {
            // Patients per branch and name: the same name in the same branch costs the same.
            $people = [];
            foreach ($this->buildBroadcastQuery()->toBase()->select(['name', 'home_branch_id'])->cursor() as $row) {
                $people[(int) $row->home_branch_id][(string) $row->name] = ($people[(int) $row->home_branch_id][(string) $row->name] ?? 0) + 1;
            }

            // Each branch's message is measured once without the name; then only each name's size is added.
            $plainText = strtr($text, SmsSegments::SWAPS);
            $plainOccasion = strtr($occasion, SmsSegments::SWAPS);
            $names = [];
            foreach ($people as $branchId => $byName) {
                $branch = $branchId ? Branch::find($branchId) : null;
                $shape = function (string $message, string $occ) use ($branch) {
                    $filled = SmsTemplate::fillMessage($message, ['[OCCASION]' => $occ], $branch);
                    return [SmsSegments::measure(str_replace('[NAME]', '', $filled)), substr_count($filled, '[NAME]')];
                };
                [$base, $times] = $shape($text, $occasion);
                [$plainBase, $plainTimes] = $swappable ? $shape($plainText, $plainOccasion) : [$base, $times];

                foreach ($byName as $name => $count) {
                    $n = $names[$name] ??= SmsSegments::measure($name);
                    $cost = self::partsWith($base, $times, $n);
                    $total += $cost * $count;
                    $plainTotal += ($swappable ? self::partsWith($plainBase, $plainTimes, $n) : $cost) * $count;
                    $min = min($min ?? $cost, $cost);
                    $max = max($max, $cost);
                    $recipients += $count;
                }
            }
        }

        $availability = SmsAvailability::check();
        // Close to a part boundary: say how much to cut and what it saves.
        $cutHint = ! $sample['unicode'] && $sample['over'] > 0 && $sample['over'] <= 40 && $recipients > 0
            ? ['chars' => $sample['over'], 'parts' => $sample['parts'] - 1, 'saves' => $recipients] : null;

        return ['recipients' => $recipients, 'total' => $total, 'min' => $min ?? 0, 'max' => $max,
            'credits' => $availability['credits'], 'available' => $availability['available'], 'reason' => $availability['reason'],
            'preview' => $preview, 'sample' => $sample, 'swappable' => $swappable, 'swapSaves' => max(0, $total - $plainTotal), 'cutHint' => $cutHint];
    }

    /** Parts for one patient: the branch message without the name, plus the name as often as it appears. */
    private static function partsWith(array $base, int $times, array $name): int
    {
        $unicode = $base['unicode'] || ($times > 0 && $name['unicode']);

        return SmsSegments::parts($unicode ? $base['chars'] + $times * $name['chars'] : $base['units'] + $times * $name['units'], $unicode);
    }

    public function saveMessage(): void
    {
        if (! $this->validMessage()) return;
        SmsTemplate::where('key', 'custom_broadcast')->update(['message' => trim($this->message)]);
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Broadcast message saved.']);
    }

    public function updatedBroadcastFilter(): void
    {
        $this->broadcastConfirmStep = false;
    }

    public function updatedMessage(): void
    {
        $this->broadcastConfirmStep = false;
    }

    public function prepareBroadcast(): void
    {
        if (! $this->validMessage()) return;
        if (! $this->occasionGiven($this->message)) return;
        if ($this->broadcastFilter === 'custom' && (empty($this->broadcastCustomMonths) || $this->broadcastCustomMonths < 1)) {
            $this->addError('broadcastCustomMonths', 'Please enter a valid number of months.');
            return;
        }

        // A link the message uses must be set for every branch the patients belong to, or it would go out as a gap.
        $missing = [];
        foreach ($this->buildBroadcastQuery()->distinct()->pluck('home_branch_id') as $branchId) {
            $branch = $branchId ? Branch::find($branchId) : null;
            foreach (ClinicLinks::missingIn($this->message, $branch) as $placeholder) {
                $missing[$placeholder][] = $branch?->name ?? 'the clinic';
            }
        }
        if ($missing) {
            $this->addError('message', 'Set these links in Settings → Clinic Links first: ' . collect($missing)
                ->map(fn ($branches, $placeholder) => $placeholder . ' (' . implode(', ', array_unique($branches)) . ')')->implode('; ') . '.');
            return;
        }

        $availability = SmsAvailability::check();
        if (! $availability['available']) {
            $this->addError('message', $availability['reason']);
            return;
        }

        $this->saveMessage();
        $cost = $this->costSummary();
        $this->broadcastRecipientCount = $cost['recipients'];
        $this->broadcastCredits        = $availability['credits'];
        $this->broadcastCreditsNeeded  = $cost['total'];
        $this->broadcastConfirmStep    = true;
    }

    public function cancelBroadcast(): void
    {
        $this->broadcastConfirmStep = false;
    }

    public function sendCustomBroadcast(): void
    {
        $text = (string) SmsTemplate::where('key', 'custom_broadcast')->value('message');
        if (trim($text) === '') {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Broadcast message is empty.']);
            $this->broadcastConfirmStep = false;
            return;
        }
        if (! $this->occasionGiven($text)) {
            $this->broadcastConfirmStep = false;
            return;
        }

        $patients = $this->buildBroadcastQuery()->with('homeBranch')->get(['id', 'name', 'contact', 'home_branch_id']);
        $clinic   = Setting::getSettings()->clinic_name ?? 'the clinic';
        $smsService = new SmsService();
        $sent = $queued = $failed = 0;
        $reasons = [];

        // Hosted clinics hand each message to the queue (one job per patient), so a big list no longer
        // runs out the request's time; offline installs still send them here, one by one.
        foreach ($patients as $patient) {
            // Each patient hears from their own branch: its name, address, phone and links.
            $msg = SmsTemplate::fillMessage($text, ['[NAME]' => $patient->name, '[CLINIC]' => $clinic, '[OCCASION]' => trim($this->occasion)], $patient->homeBranch);
            $result = $smsService->send($patient->contact, $msg, $patient->id, 'custom_broadcast');
            if (!$result['success']) {
                $failed++;
                $reasons[$result['error'] ?? 'Unknown error.'] = true;
            } elseif ($result['queued'] ?? false) {
                $queued++;
            } else {
                $sent++;
            }
        }

        $this->broadcastConfirmStep = false;
        $done = array_filter(["Sent: {$sent}" => $sent, "Queued to send: {$queued}" => $queued, "Failed: {$failed}" => $failed]);
        $this->dispatch('notify', ...[
            'type'    => $failed === 0 ? 'success' : 'warning',
            'message' => 'Broadcast ' . ($queued ? 'on its way' : 'complete') . ' — ' . (implode(', ', array_keys($done)) ?: 'Sent: 0') . '.'
                . ($reasons ? ' Why: ' . implode(' ', array_keys($reasons)) . ' Each one is in SMS Logs.' : '')
                . ($queued ? ' Delivery shows in SMS logs within a few minutes.' : ''),
        ]);
    }

    /** The message is there, short enough, and uses only placeholders a broadcast fills. */
    private function validMessage(): bool
    {
        $this->validate(['message' => 'required|string|max:1000'], ['message.required' => 'Write the message first.']);
        if ($unknown = SmsTemplate::unknownPlaceholders($this->message, $this->placeholders())) {
            $this->addError('message', 'A broadcast cannot fill ' . implode(', ', $unknown) . '. Use only the placeholders listed under the message.');
            return false;
        }

        return true;
    }

    /** [OCCASION] needs the occasion typed in, or patients would get the bracket. */
    private function occasionGiven(string $text): bool
    {
        if (str_contains($text, '[OCCASION]') && trim($this->occasion) === '') {
            $this->addError('occasion', 'Say what the occasion is (for example Christmas); it replaces [OCCASION].');
            return false;
        }

        return true;
    }

    /** @return list<string> */
    private function placeholders(): array
    {
        return array_values(array_unique(array_merge(['[NAME]', '[CLINIC]', '[OCCASION]'], SmsTemplate::CONTEXT_PLACEHOLDERS)));
    }

    /** Patients in the chosen group with a number, leaving out those who asked for no SMS or no marketing. */
    private function buildBroadcastQuery(?string $filter = null)
    {
        $filter ??= $this->broadcastFilter;
        $query = Patient::whereNotNull('contact')->where('contact', '!=', '')
            ->where(fn ($q) => $q->whereNull('sms_opt_out')->orWhere('sms_opt_out', false))
            ->where(fn ($q) => $q->whereNull('marketing_opt_out')->orWhere('marketing_opt_out', false));
        $today = now();

        if ($filter === 'this_year') {
            $query->whereHas('consultations', fn ($q) => $q->whereYear('created_at', $today->year));
        } elseif ($filter === 'last_24_months') {
            $query->whereHas('consultations', fn ($q) => $q->where('created_at', '>=', $today->copy()->subMonths(24)));
        } elseif ($filter === 'custom') {
            $months = max(1, (int) ($this->broadcastCustomMonths ?? 24));
            $query->whereHas('consultations', fn ($q) => $q->where('created_at', '>=', $today->copy()->subMonths($months)));
        }

        return $query;
    }

    public function render()
    {
        return view('livewire.admin.broadcast-component', [
            'patientPlaceholders' => ['[NAME]', '[CLINIC]', '[OCCASION]', '[BRANCH]', '[BRANCH_ADDRESS]', '[BRANCH_PHONE]'],
            'linkPlaceholders' => array_values(array_diff($this->placeholders(), ['[NAME]', '[CLINIC]', '[OCCASION]', '[BRANCH]', '[BRANCH_ADDRESS]', '[BRANCH_PHONE]'])),
            'cost' => $this->costSummary(),
            'sampleName' => self::SAMPLE_NAME,
        ])->layout('layouts.admin.admin-layout');
    }
}
