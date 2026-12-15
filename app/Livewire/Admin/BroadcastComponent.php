<?php

namespace App\Livewire\Admin;

use App\Livewire\Concerns\RequiresSuperAdmin;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\SmsBroadcast;
use App\Models\SmsLog;
use App\Models\SmsTemplate;
use App\Services\Messaging\MessageDispatcher;
use App\Services\Messaging\SmsBroadcastRunner;
use App\Support\Messaging\ClinicLinks;
use App\Support\Messaging\SmsAvailability;
use App\Support\Messaging\SmsSegments;
use App\Support\Messaging\SmsShortener;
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
    /** Patients in the group whose number already got this exact text lately (skipped); null when it cannot be told ahead. */
    public ?int $broadcastAlreadyHad = null;
    /** Patients in each fixed group, counted once when the page opens. */
    public array $groupCounts = [];

    /** A suggested rewrite shown beside the current message until applied or cancelled. */
    public ?string $proposal = null;
    public string $proposalReason = '';

    private const SAMPLE_NAME = 'Ama Mensah';
    /** A Ghana phone number typed into the message: 0XXXXXXXXX or +233XXXXXXXXX, spaces allowed. */
    private const PHONE_PATTERN = '/(?<!\\d)(?:\\+233|0)\\s?\\d{2}\\s?\\d{3}\\s?\\d{4}(?!\\d)/';

    private array $peopleCache = [];
    private array $nameSizes = [];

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
        $this->cancelProposal();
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
     */
    public function costSummary(): array
    {
        $occasion = $this->occasionText();
        $text = (string) $this->message;
        $preview = $this->sampleOf($text);
        $sample = SmsSegments::analyse($preview);
        $cost = $this->countCost($text, $occasion);
        // Numbers that already got this exact text are skipped when it sends, so they cost nothing.
        $alreadyHad = $cost['recipients'] > 0 ? (int) $this->alreadyHadCount(trim($text)) : 0;
        $everyone = $cost['total'];
        $cost['total'] = max(0, $cost['total'] - $alreadyHad * max(1, $cost['max']));
        $cost['alreadyHad'] = $alreadyHad;

        $swappable = array_values(array_intersect($sample['special'], array_keys(SmsSegments::SWAPS)));
        $swapSaves = $swappable ? max(0, $everyone - $this->countCost(strtr($text, SmsSegments::SWAPS), strtr($occasion, SmsSegments::SWAPS))['total']) : 0;

        $availability = SmsAvailability::check();
        // Close to a part boundary: say how much to cut and what it saves.
        $cutHint = ! $sample['unicode'] && $sample['over'] > 0 && $sample['over'] <= 40 && $cost['recipients'] > 0
            ? ['chars' => $sample['over'], 'parts' => $sample['parts'] - 1, 'saves' => $cost['recipients']] : null;

        // Placeholders that grow long once filled in, and whether dropping one alone saves a part.
        $placeholderCosts = [];
        if ($sample['parts'] > 1) {
            foreach ($this->placeholders() as $ph) {
                if ($ph === '[NAME]' || ! str_contains($text, $ph)) continue;
                $chars = mb_strlen($this->sampleOf($ph)) * substr_count($text, $ph);
                if ($chars < 8) continue;
                $without = SmsSegments::analyse($this->sampleOf(SmsShortener::tidySpacing(str_replace($ph, '', $text))));
                $placeholderCosts[] = ['placeholder' => $ph, 'chars' => $chars, 'fits' => $without['parts'] < $sample['parts']];
            }
            usort($placeholderCosts, fn ($a, $b) => $b['chars'] <=> $a['chars']);
            $placeholderCosts = array_slice($placeholderCosts, 0, 3);
        }

        // A phone number typed in: [BRANCH_PHONE] gives each branch's patients their own branch number.
        $phoneHint = ! str_contains($text, '[BRANCH_PHONE]') && preg_match(self::PHONE_PATTERN, $text)
            && trim((string) $this->sampleOf('[BRANCH_PHONE]')) !== '';

        $proposal = null;
        if ($this->proposal !== null) {
            $proposedPreview = $this->sampleOf($this->proposal);
            $proposedCost = $this->countCost($this->proposal, $occasion);
            $proposal = ['text' => $this->proposal, 'reason' => $this->proposalReason, 'preview' => $proposedPreview,
                'sample' => SmsSegments::analyse($proposedPreview), 'total' => $proposedCost['total'],
                'saves' => $everyone - $proposedCost['total'], 'charsSaved' => mb_strlen($preview) - mb_strlen($proposedPreview)];
        }

        return $cost + ['credits' => $availability['credits'], 'available' => $availability['available'], 'reason' => $availability['reason'],
            'preview' => $preview, 'spill' => SmsSegments::spill($preview), 'sample' => $sample, 'swappable' => $swappable,
            'swapSaves' => $swapSaves, 'cutHint' => $cutHint, 'placeholderCosts' => $placeholderCosts, 'phoneHint' => $phoneHint,
            'proposal' => $proposal];
    }

    /** Suggest the message with safe tidy-ups (spacing, date endings, short months, "&"). */
    public function proposeShorter(): void
    {
        $shorter = SmsShortener::shorten($this->message);
        if ($shorter === trim($this->message)) {
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'Nothing left to tidy safely. Shorten the wording by hand — the red part is what spills into another SMS.']);
            return;
        }
        $this->proposal = $shorter;
        $this->proposalReason = 'Shortened safely: plain characters for special ones, spacing, date endings, short month names and "&" for "and". The meaning stays the same.';
    }

    /** Suggest the message without one long placeholder. */
    public function proposeWithout(string $placeholder): void
    {
        abort_unless(in_array($placeholder, $this->placeholders(), true) && $placeholder !== '[NAME]', 422);
        $this->proposal = SmsShortener::tidySpacing(str_replace($placeholder, '', $this->message));
        $this->proposalReason = "Without {$placeholder}. Check the sentence still reads well; edit it after applying if needed.";
    }

    /** Suggest the message with the typed phone number replaced by each branch's own number. */
    public function proposeBranchPhone(): void
    {
        $this->proposal = preg_replace(self::PHONE_PATTERN, '[BRANCH_PHONE]', $this->message, 1);
        $this->proposalReason = 'Each branch\'s patients get their own branch phone number.';
    }

    public function applyProposal(): void
    {
        if ($this->proposal !== null) {
            $this->message = $this->proposal;
        }
        $this->cancelProposal();
        $this->broadcastConfirmStep = false;
    }

    public function cancelProposal(): void
    {
        $this->proposal = null;
        $this->proposalReason = '';
    }

    private function occasionText(): string
    {
        return trim($this->occasion) !== '' ? trim($this->occasion) : '[OCCASION]';
    }

    /** Text as the sample patient in the current branch would get it. */
    private function sampleOf(string $text): string
    {
        return SmsTemplate::fillMessage($text, ['[NAME]' => self::SAMPLE_NAME, '[OCCASION]' => $this->occasionText()]);
    }

    /** Recipients by branch and name (the same name in the same branch costs the same), loaded once per request. */
    private function people(): array
    {
        $key = $this->broadcastFilter . '|' . (int) $this->broadcastCustomMonths;
        if (($this->peopleCache['key'] ?? null) !== $key) {
            $people = [];
            if ($this->broadcastFilter !== 'custom' || (int) $this->broadcastCustomMonths >= 1) {
                foreach ($this->buildBroadcastQuery()->toBase()->select(['name', 'home_branch_id'])->cursor() as $row) {
                    $people[(int) $row->home_branch_id][(string) $row->name] = ($people[(int) $row->home_branch_id][(string) $row->name] ?? 0) + 1;
                }
            }
            $this->peopleCache = ['key' => $key, 'people' => $people];
        }

        return $this->peopleCache['people'];
    }

    /**
     * Exact credits for a text: each branch's message is measured once without the name, then only
     * each name's size is added.
     *
     * @return array{recipients: int, total: int, min: int, max: int}
     */
    private function countCost(string $text, string $occasion): array
    {
        $total = 0; $min = null; $max = 0; $recipients = 0;
        if (trim($text) !== '') {
            foreach ($this->people() as $branchId => $byName) {
                $filled = SmsTemplate::fillMessage($text, ['[OCCASION]' => $occasion], $branchId ? Branch::find($branchId) : null);
                $base = SmsSegments::measure(str_replace('[NAME]', '', $filled));
                $times = substr_count($filled, '[NAME]');
                foreach ($byName as $name => $count) {
                    $n = $this->nameSizes[$name] ??= SmsSegments::measure($name);
                    $parts = self::partsWith($base, $times, $n);
                    $total += $parts * $count;
                    $min = min($min ?? $parts, $parts);
                    $max = max($max, $parts);
                    $recipients += $count;
                }
            }
        }

        return ['recipients' => $recipients, 'total' => $total, 'min' => $min ?? 0, 'max' => $max];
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
        $this->cancelProposal();
    }

    public function prepareBroadcast(): void
    {
        if (SmsBroadcastRunner::current()) {
            $this->addError('message', 'A broadcast is still sending. Wait for it to finish, or stop it, before sending another.');
            return;
        }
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
        $this->broadcastAlreadyHad     = str_contains($this->message, '[NAME]') ? null : $cost['alreadyHad'];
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
        if (SmsBroadcastRunner::current()) {
            $this->broadcastConfirmStep = false;
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'A broadcast is still sending.']);
            return;
        }

        // The send runs in batches in the background (or, with no queue, as this page asks for them),
        // so a big list no longer dies with this request. Progress shows on the page.
        $runner = app(SmsBroadcastRunner::class);
        $broadcast = $runner->start($text, trim($this->occasion), $this->broadcastFilter, $this->broadcastCustomMonths, auth()->id());
        if (! app(MessageDispatcher::class)->queues()) {
            $runner->runBatch($broadcast, SmsBroadcastRunner::PAGE_BATCH);
        }

        $this->broadcastConfirmStep = false;
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Broadcast started for '
            . number_format($broadcast->total) . ' patient(s). Progress shows below; you can leave this page.']);
    }

    /** The page's poll while a send runs: with no queue it sends the next batch, otherwise it restarts a lost one. */
    public function tick(): void
    {
        $broadcast = SmsBroadcastRunner::current();
        if (! $broadcast) return;
        $runner = app(SmsBroadcastRunner::class);
        if (! app(MessageDispatcher::class)->queues()) {
            $runner->runBatch($broadcast, SmsBroadcastRunner::PAGE_BATCH);
        } elseif (SmsBroadcastRunner::stalled($broadcast)) {
            $runner->carryOn($broadcast);
        }
    }

    public function stopBroadcast(int $id): void
    {
        $broadcast = SmsBroadcast::findOrFail($id);
        app(SmsBroadcastRunner::class)->stop($broadcast, 'Stopped by ' . (auth()->user()?->name ?? 'staff') . '.');
        $this->dispatch('notify', ...['type' => 'info', 'message' => 'Broadcast stopped. Messages already handed over still go out.']);
    }

    public function resumeBroadcast(int $id): void
    {
        if (SmsBroadcastRunner::current()) return;
        $broadcast = SmsBroadcast::findOrFail($id);
        $availability = SmsAvailability::check();
        if (! $availability['available']) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => $availability['reason']]);
            return;
        }
        $runner = app(SmsBroadcastRunner::class);
        $runner->resume($broadcast);
        if (! app(MessageDispatcher::class)->queues()) {
            $runner->runBatch($broadcast, SmsBroadcastRunner::PAGE_BATCH);
        }
    }

    /**
     * How many in the group already got this exact text as a broadcast lately. Only known ahead when
     * the text has no [NAME] (then every patient of a branch gets the same words).
     */
    private function alreadyHadCount(string $text): ?int
    {
        if (str_contains($text, '[NAME]') || $text === '') return null;
        $occasion = trim($this->occasion);
        $count = 0;
        foreach (array_keys($this->people()) as $branchId) {
            $filled = SmsTemplate::fillMessage($text, ['[CLINIC]' => Setting::getSettings()->clinic_name ?? 'the clinic', '[OCCASION]' => $occasion],
                $branchId ? Branch::find($branchId) : null);
            $numbers = SmsLog::where('template_key', 'custom_broadcast')->where('message', $filled)->whereIn('status', ['queued', 'sent'])
                ->where('created_at', '>=', now()->subDays(SmsBroadcastRunner::ALREADY_HAD_DAYS))->distinct()->pluck('recipient');
            if ($numbers->isEmpty()) continue;
            $patients = $this->buildBroadcastQuery()->where('home_branch_id', $branchId ?: null)->get(['contact']);
            $set = array_flip($numbers->all());
            $count += $patients->filter(fn ($p) => isset($set[\App\Support\Messaging\PhoneNumber::normalize($p->contact)]))->count();
        }

        return $count;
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
        return SmsBroadcastRunner::audience($filter ?? $this->broadcastFilter, $this->broadcastCustomMonths);
    }

    public function render()
    {
        return view('livewire.admin.broadcast-component', [
            'patientPlaceholders' => ['[NAME]', '[CLINIC]', '[OCCASION]', '[BRANCH]', '[BRANCH_ADDRESS]', '[BRANCH_PHONE]'],
            'linkPlaceholders' => array_values(array_diff($this->placeholders(), ['[NAME]', '[CLINIC]', '[OCCASION]', '[BRANCH]', '[BRANCH_ADDRESS]', '[BRANCH_PHONE]'])),
            'cost' => $this->costSummary(),
            'sampleName' => self::SAMPLE_NAME,
            // The send going now, or the last one from the past two days.
            'broadcast' => SmsBroadcast::where(fn ($q) => $q->where('status', 'running')->orWhere('created_at', '>=', now()->subDays(2)))
                ->with('user:id,name')->latest('id')->first(),
        ])->layout('layouts.admin.admin-layout');
    }
}
