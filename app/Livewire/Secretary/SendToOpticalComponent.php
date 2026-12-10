<?php

namespace App\Livewire\Secretary;

use App\Models\OpticalOrderRequest;
use App\Models\Refractions;
use App\Services\OpticalLinks\OpticalLinkService;
use App\Services\OpticalLinks\OpticalOrderPageService;
use App\Support\Optical\ClinicSpectacleBilling;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/** The "Send to Optical Centre" dialog on the Spectacles page. */
class SendToOpticalComponent extends Component
{
    /** Same rule as ordering here (Spectacle Orders): a part or full payment at POS first. */
    private const UNPAID = 'Record a part or full payment at POS before sending to an optical centre.';

    public bool $open = false;
    #[Locked]
    public ?int $refractionId = null;
    public ?int $partnerId = null;
    public string $frameChoice = 'patient_chooses';
    /** The frame on the patient's paid POS bill: it goes with them, so the frame choice is fixed. */
    #[Locked]
    public ?string $paidFrame = null;
    public string $frameNotes = '';
    public string $lensNotes = '';
    public string $urgency = 'normal';
    public string $notes = '';
    /** Check lenses (8 Dec 2026): the centre's stock lenses for this Rx, and the one picked to hold. */
    #[Locked]
    public array $lensOptions = [];
    #[Locked]
    public bool $lensChecked = false;
    public string $lensKey = '';
    /** The centre's lens lines (10 Dec 2026), "design|coating[|form]" => label, and the one wanted ('' = the centre chooses). */
    #[Locked]
    public array $lensLines = [];
    public string $lensLine = '';

    #[On('send-to-optical')]
    public function start(int $refractionId): void
    {
        $refraction = Refractions::with('consultation.patient')->findOrFail($refractionId);
        abort_unless($refraction->dispensing_required && $refraction->dispensing_authorized_at, 403);
        $summary = ClinicSpectacleBilling::summary($refraction);
        if (! ClinicSpectacleBilling::paidEnough($summary)) {
            $this->dispatch('notify', type: 'error', message: self::UNPAID);
            return;
        }
        $this->reset(['frameNotes', 'lensNotes', 'notes', 'lensOptions', 'lensChecked', 'lensKey', 'lensLines', 'lensLine']);
        // A frame already paid for at POS goes with the patient: say so, and which one.
        $this->paidFrame = ClinicSpectacleBilling::paidFrame($refraction, $summary);
        $this->frameChoice = $this->paidFrame !== null ? 'clinic_frame' : 'patient_chooses';
        $this->frameNotes = $this->paidFrame !== null ? 'Frame paid at the clinic: '.$this->paidFrame : '';
        $this->urgency = 'normal';
        $this->refractionId = $refraction->id;
        $targets = app(OpticalLinkService::class)->sendTargets();
        $this->partnerId = $targets->count() === 1 ? $targets->first()->id : null;
        $this->resetErrorBag();
        $this->open = true;
        $this->loadLensLines();
    }

    /** A new centre has its own stock: the last check no longer applies. */
    public function updatedPartnerId(): void
    {
        $this->reset(['lensOptions', 'lensChecked', 'lensKey', 'lensLines', 'lensLine']);
        $this->loadLensLines();
    }

    /**
     * The chosen centre's lens lines, with the one that fits the doctor's lens type already chosen, and its stock
     * checked straight away (10 Dec 2026): the clinic sees at once whether the centre has it or orders it in.
     */
    private function loadLensLines(): void
    {
        $partner = $this->partnerId ? app(OpticalLinkService::class)->sendTargets()->firstWhere('id', (int) $this->partnerId) : null;
        $refraction = $this->refractionId ? Refractions::find($this->refractionId) : null;
        if (! $partner || ! $refraction) return;
        $this->lensLines = app(OpticalOrderPageService::class)->lensLines($partner);
        $this->lensLine = (string) \App\Support\Optical\LensLines::match($this->lensLines, $refraction->lensType, OpticalLinkService::rxFromRefraction($refraction));
        if ($this->lensLine !== '') $this->checkLenses();
    }

    /** Another line: the lens held for the last one no longer fits. */
    public function updatedLensLine(): void
    {
        if (! array_key_exists($this->lensLine, $this->lensLines)) $this->lensLine = '';
        if ($this->lensChecked) $this->pickInLine();
        elseif ($this->lensLine !== '') $this->checkLenses();
    }

    /** The stock options of the wanted line (all of them when the centre chooses). */
    public function lineOptions(): array
    {
        return $this->lensLine === '' ? $this->lensOptions : array_values(array_filter($this->lensOptions, fn ($o) => ($o['line'] ?? '') === $this->lensLine));
    }

    /** Holds the best lens of the wanted line: both eyes in stock first, then the cheapest. */
    private function pickInLine(): void
    {
        $options = $this->lineOptions();
        if (collect($options)->contains('key', $this->lensKey)) return;
        if ($this->lensLine === '') { $this->lensKey = ''; return; }
        $best = collect($options)->sortBy([
            fn ($a, $b) => (($b['od'] === 'In stock') + ($b['os'] === 'In stock')) <=> (($a['od'] === 'In stock') + ($a['os'] === 'In stock')),
            fn ($a, $b) => ($a['price'] ?? 0) <=> ($b['price'] ?? 0),
        ])->first();
        $this->lensKey = $best['key'] ?? '';
    }

    /** The chosen centre's stock lenses for this prescription, with the trade price if the centre shows prices. */
    public function checkLenses(): void
    {
        $this->resetErrorBag('lensKey');
        if (! $this->partnerId) {
            throw ValidationException::withMessages(['partnerId' => 'Choose the optical centre first.']);
        }
        $partner = app(OpticalLinkService::class)->sendTargets()->firstWhere('id', (int) $this->partnerId);
        $refraction = $this->refractionId ? Refractions::find($this->refractionId) : null;
        abort_unless($partner && $refraction, 404);
        $this->lensOptions = app(OpticalOrderPageService::class)->lensOptionsWithLine($partner, OpticalOrderPageService::dataFromRx(OpticalLinkService::rxFromRefraction($refraction)));
        $this->lensChecked = true;
        if (! collect($this->lensOptions)->contains('key', $this->lensKey)) $this->lensKey = '';
        $this->pickInLine();
    }

    public function send(): void
    {
        // Fixed when the frame was paid at POS; only offered then.
        if ($this->paidFrame !== null) $this->frameChoice = 'clinic_frame';
        $this->validate([
            'partnerId' => 'required|integer',
            'frameChoice' => 'required|in:'.implode(',', array_keys($this->frameChoices())),
            'frameNotes' => 'nullable|string|max:1000',
            'lensNotes' => 'nullable|string|max:1000',
            'urgency' => 'required|in:normal,urgent',
            'notes' => 'nullable|string|max:2000',
        ], ['partnerId.required' => 'Choose the optical centre.']);
        $refraction = Refractions::with(['consultation.patient', 'lensOrder'])->findOrFail((int) $this->refractionId);
        // Checked again on Send: the payment may have been refunded while the dialog was open.
        if (! ClinicSpectacleBilling::paidEnough(ClinicSpectacleBilling::summary($refraction))) {
            throw ValidationException::withMessages(['partnerId' => self::UNPAID]);
        }
        $request = app(OpticalLinkService::class)->send($refraction, (int) $this->partnerId, [
            'frame_choice' => $this->frameChoice, 'frame_notes' => $this->frameNotes, 'lens_notes' => $this->lensNotes,
            'urgency' => $this->urgency, 'notes' => $this->notes,
            'lens_choice' => $this->lensKey !== '' && collect($this->lineOptions())->contains('key', $this->lensKey) ? $this->lensKey : null,
            'lens_line' => array_key_exists($this->lensLine, $this->lensLines) ? $this->lensLine : '',
        ], auth()->user());
        $this->open = false;
        $this->dispatch('optical-request-sent');
        $held = data_get($request->lens_choice, 'label');
        $this->dispatch('notify', type: 'success', message: 'Sent to '.($request->opticalClinic?->name ?? 'the optical centre').($held ? ', holding '.$held : '').'. Follow it in Sent to Optical.');
    }

    /** "Frame paid at the clinic" only when a frame is on the paid POS bill. */
    public function frameChoices(): array
    {
        return $this->paidFrame !== null
            ? OpticalOrderRequest::FRAME_CHOICES
            : \Illuminate\Support\Arr::except(OpticalOrderRequest::FRAME_CHOICES, ['clinic_frame']);
    }

    public function render()
    {
        $refraction = $this->open && $this->refractionId ? Refractions::with('consultation.patient')->find($this->refractionId) : null;

        return view('livewire.secretary.send-to-optical-component', [
            'refraction' => $refraction,
            'targets' => $this->open ? app(OpticalLinkService::class)->sendTargets() : collect(),
            'rx' => $refraction ? OpticalLinkService::rxFromRefraction($refraction) : null,
            'lensCurrency' => $this->lensChecked && ($partner = app(OpticalLinkService::class)->sendTargets()->firstWhere('id', (int) $this->partnerId))
                ? app(OpticalOrderPageService::class)->currency($partner) : '',
        ]);
    }
}
