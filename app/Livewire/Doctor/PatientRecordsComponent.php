<?php

namespace App\Livewire\Doctor;

use App\Enums\DosageForm;
use App\Support\Clinical\DrugCourse;
use App\Support\Clinical\DrugInstructions;
use App\Support\Clinical\PrescriptionLines;
use App\Models\Consultations;
use App\Models\Appointments;
use App\Services\LicenseService;
use App\Support\Feature;
use App\Models\Cart;
use App\Models\AuditTrail;
use App\Models\ConsultationNote;
use App\Models\PatientDocument;
use App\Models\Referral;
use Livewire\Component;
use Livewire\WithPagination;
use Livewire\WithFileUploads;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\CashierPatientClearance;
use App\Models\Product;
use App\Models\PatientLegacyMedication;
use App\Models\Refractions;
use App\Enums\ProductFrequency;
use Illuminate\Validation\Rules\Enum;
use Carbon\Carbon;
use App\Livewire\Traits\HasAppointmentBooking;
use App\Models\Setting;
use App\Models\LensOption;
use App\Models\LensOrder;

class PatientRecordsComponent extends Component
{
    use WithPagination;
    use WithFileUploads;
    use HasAppointmentBooking;

    protected $paginationTheme = 'tailwind';

    // Active Tab Management
    public $activeTab = 'history';
    public int $consultationCount = 0;
    public int $patientDocumentCount = 0;
    public int $legacyPaymentCount = 0;
    public int $auditLimit = 5;

    // Search
    public $searchTerm = null;
    /** Previous Visits list filter (redesigned layout): '', 'glaucoma', 'high_iop', 'rx' or 'hide_empty'. */
    public string $historyFilter = '';

    // Patient & Clearance
    public $patient;
    public $clearance;
    
    // Consultation state
    private const BLANK_STATE = ['odq' => [], 'odq_details' => [], 'examination_assessments' => []];
    /** The refraction fields of $state. */
    private const REFRACTION_KEYS = [
        'objective_method', 'objective_od_sphere', 'objective_od_cylinder', 'objective_od_axis',
        'objective_od_va', 'objective_os_sphere', 'objective_os_cylinder', 'objective_os_axis',
        'objective_os_va', 'objective_notes', 'subjective_od_sphere', 'subjective_od_cylinder',
        'subjective_od_axis', 'subjective_od_add', 'subjective_od_bcva', 'subjective_os_sphere',
        'subjective_os_cylinder', 'subjective_os_axis', 'subjective_os_add', 'subjective_os_bcva',
        'subjective_notes', 'dispensing_required', 'refractionOD', 'refractionOS', 'refractionOD_distance_va',
        'refractionOD_ADD', 'refractionOD_near_va', 'refractionOS_distance_va',
        'refractionOS_ADD', 'refractionOS_near_va', 'refractionnotes', 'pd', 'lensType',
    ];
    public $state = self::BLANK_STATE;
    /** Next routine eye exam due (Y-m-d), saved on the patient; drives the recall SMS. */
    public $nextExamDueOn = null;
    public $consultation;
    public $consultationID;
    public $isEditMode = false;
    public $clinicalAddendum = '';
    /** Management tab: what the patient was told ("Advised lubricants, review in 3 months"), on the visit card. */
    public $managementNote = '';
    /** A signed addendum to the management note once it has locked. */
    public $managementAddendum = '';

    // Product management
    public $selectedProductId;
    public $productQuantity;
    public $lensProducts = [];
    /** The lens product chosen in the refraction form, so a new choice replaces it. */
    public $refractionLensProductId = null;
    /** Saved, unpaid lens lines the doctor swapped for another lens: removed when the refraction is saved. */
    public array $releasedLensCartIds = [];
    public $productPrice;
    public $productsList = [];
    /** Drugs for the patient to buy at a pharmacy (OutsidePrescription): never billed or taken from stock. */
    public $outsideDrugs = [];
    /** Cart lines and outside drugs this screen loaded: a save only removes lines it knew about, never one a colleague added since. */
    public array $loadedCartIds = [];
    public array $loadedOutsideIds = [];

    // Product search (INLINE SEARCH)
    public $productSearch = '';
    public $searchResults = [];
    /** Drugs in the product list that match the search but are out of stock: offered to buy outside. */
    public $outOfStockResults = [];
    public $selectedProduct = null;
    public $diagnosisSearch = '';
    public $selectedDiagnoses = [];

    // Patient document uploads
    public $documentFiles = [];
    public $documentType = 'fundus_photo';
    /** OD, OS, OU or '' (not about one eye): redesigned Clinical Documents tab. */
    public $documentEye = '';
    public $documentTitle = '';
    public $documentNotes = '';
    public $documentConsultationId = '';
    public $documentUploadKey = 0;
    public $selectedVisitSummaries = [];
    public $consultationHistoryExpanded = false;
    
    // Refraction properties
    public $refractionOD, $refractionOS, $notes, $lensType, $pd;
    public $refractionOD_distance_va, $refractionOD_ADD, $refractionOD_near_va;
    public $refractionOS_distance_va, $refractionOS_ADD, $refractionOS_near_va;
    public $refractionnotes;
    public $checkRefraction;
    public string $refractionSection = 'objective';
    /** Why a saved refraction is being changed, when the change is a correction (refractionMode). */
    public string $refractionCorrectionReason = '';
    /** The consultation whose refraction is in the form (null before one is chosen). */
    #[\Livewire\Attributes\Locked]
    public ?int $refractionLoadedFor = null;
public $editingAppointmentId = null;
public $isEditingAppointment = false;

    // Frequency & Eye editing
    public $editingFrequencyIndex = null;

    // Appointment section visibility
    public $showAppointmentSection = false;

    // VA notation preference loaded from clinic settings ('6m' or '20ft')
    public string $vaNotation = '6m';
    public bool $smsReminderAvailable = false;
    public bool $whatsAppReminderAvailable = false;

    private const NORMAL_EXAM_FINDINGS = [
        'lids' => 'Normal',
        'conjunctiva' => 'White and quiet',
        'cornea' => 'Clear',
        'iris' => 'Normal pattern',
        'pupil' => 'Round, regular and reactive',
        'ac' => 'Deep and quiet',
        'lens' => 'Clear',
        'vitreous' => 'Clear',
        'fundus' => 'Normal',
    ];

    // ===================================
    // DIAGNOSIS METHODS
    // ===================================

    public function getDiagnosisResultsProperty()
    {
        $term = trim((string) $this->diagnosisSearch);
        if ($this->activeTab !== 'consultation' || mb_strlen($term) < 2) return [];

        // Any word of the name: "glau" finds "Chronic Angle Closure Glaucoma"; names starting with it come first.
        $like = addcslashes($term, '%_\\');
        return \App\Models\Diagnosis::query()
            ->select(['id', 'name'])
            ->where(fn ($q) => $q->where('name', 'like', $like . '%')->orWhere('name', 'like', '% ' . $like . '%'))
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 ELSE 1 END', [$like . '%'])
            ->orderBy('name')
            ->limit(10)
            ->get()
            ->each(fn ($d) => $d->consultations_count = $this->diagnosisUseCount($d->id));
    }

    public function addDiagnosis($id, $name)
    {
        if ($this->consultationFieldsLocked) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Diagnosis is locked for this consultation. Addenda remain available.']);
            return;
        }

        if (!collect($this->selectedDiagnoses)->contains('id', $id)) {
            $this->selectedDiagnoses[] = ['id' => $id, 'name' => $name];
        }
        $this->diagnosisSearch = '';
    }

    /**
     * 25 Nov 2026: a diagnosis missing from the clinic's list is added from the consultation itself
     * and selected for this visit. A name already on the list (any letter case) is selected instead.
     */
    public function createDiagnosis(): void
    {
        if ($this->consultationFieldsLocked) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Diagnosis is locked for this consultation. Addenda remain available.']);
            return;
        }

        $name = preg_replace('/\s+/', ' ', trim((string) $this->diagnosisSearch));
        $this->diagnosisSearch = $name;
        $this->validate(['diagnosisSearch' => 'required|string|min:3|max:255'], [], ['diagnosisSearch' => 'diagnosis name']);

        $diagnosis = \App\Models\Diagnosis::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if (! $diagnosis) {
            $diagnosis = \App\Models\Diagnosis::create(['name' => $name]);
            AuditTrail::record('diagnosis.created', "Added diagnosis \"{$name}\" from a consultation", $diagnosis, [], ['name' => $name], $this->patient->id ?? null);
        }

        $this->addDiagnosis($diagnosis->id, $diagnosis->name);
    }

    /** Enter in the search box: an exact or single match is selected; nothing found adds it. */
    public function pickOrCreateDiagnosis(): void
    {
        $term = mb_strtolower(trim((string) $this->diagnosisSearch));
        if (mb_strlen($term) < 2) return;
        $results = collect($this->diagnosisResults);
        $match = $results->first(fn ($d) => mb_strtolower($d->name) === $term) ?? ($results->count() === 1 ? $results->first() : null);

        if ($match) {
            $this->addDiagnosis($match->id, $match->name);
        } elseif ($results->isEmpty()) {
            $this->createDiagnosis();
        }
    }

    /** How many visits carry this diagnosis, for the rename warning. */
    public function diagnosisUseCount(int $id): int
    {
        // Every visit in the clinic, all branches: the name is shared by all of them.
        return DB::table('consultation_diagnosis')->where('diagnosis_id', $id)->count();
    }

    /** Fix a diagnosis name in the clinic's list (it changes on every visit that uses it). */
    public function renameDiagnosis(int $id, string $name): bool
    {
        if ($this->consultationFieldsLocked) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Diagnosis is locked for this consultation. Addenda remain available.']);
            return false;
        }

        $diagnosis = \App\Models\Diagnosis::findOrFail($id);
        $name = preg_replace('/\s+/', ' ', trim($name));
        $validator = Validator::make(['name' => $name], [
            'name' => ['required', 'string', 'min:3', 'max:255',
                \Illuminate\Validation\Rule::unique('diagnoses', 'name')
                    ->where(fn ($q) => $q->where('clinic_id', \App\Models\Diagnosis::clinicIdForWrite()))
                    ->ignore($diagnosis->id)],
        ], ['name.unique' => 'Another diagnosis already has this name. Pick it from the list instead.'], ['name' => 'diagnosis name']);
        if ($validator->fails()) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => $validator->errors()->first('name')]);
            return false;
        }

        $old = $diagnosis->name;
        if ($old === $name) return true;
        $diagnosis->update(['name' => $name]);
        AuditTrail::record('diagnosis.renamed', "Renamed diagnosis \"{$old}\" to \"{$name}\" from a consultation", $diagnosis, ['name' => $old], ['name' => $name], $this->patient->id ?? null);

        $this->selectedDiagnoses = collect($this->selectedDiagnoses)
            ->map(fn ($d) => (int) $d['id'] === $diagnosis->id ? ['id' => $d['id'], 'name' => $name] : $d)->values()->all();
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Diagnosis renamed.']);

        return true;
    }

    public function removeDiagnosis($index)
    {
        if ($this->consultationFieldsLocked) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Diagnosis is locked for this consultation. Addenda remain available.']);
            return;
        }

        if (isset($this->selectedDiagnoses[$index])) {
            unset($this->selectedDiagnoses[$index]);
            $this->selectedDiagnoses = array_values($this->selectedDiagnoses);
        }
    }
    
    // ===================================
    // MOUNT & INITIALIZATION
    // ===================================

    public function mount(CashierPatientClearance $clearance)
    {
        if (auth()->user()->hasRole('Doctor')) {
            abort_unless($clearance->patient()->exists(), 403);
        }

        $this->clearance = $clearance;
        $this->patient = $clearance->patient;
        $this->consultationCount = Consultations::chart($this->patient->id)->count();
        $this->patientDocumentCount = PatientDocument::withoutGlobalScope('branch')->where('patient_id', $this->patient->id)->count();
        $this->legacyPaymentCount = \App\Models\PatientLegacyPayment::where('patient_id', $this->patient->id)->count();
        $settings = Setting::getSettings();
        $this->vaNotation = $settings->va_notation ?? '6m';
        $this->smsReminderAvailable = (bool) $settings->sms_enabled;
        $this->whatsAppReminderAvailable = (bool) $settings->whatsapp_enabled;
        $this->appointmentPatientId = $this->patient->id;
        $this->appointmentSelectedPatientName = $this->patient->name;
        $this->appointmentTitle = 'Follow-up Visit';
        $this->appointmentRecallCategory = 'Routine Review';
        $this->appointmentReminderChannel = $this->whatsAppReminderAvailable ? 'whatsapp' : ($this->smsReminderAvailable ? 'sms' : 'none');

        $this->nextExamDueOn = $this->patient->next_exam_due_on?->toDateString();

        // Initialize appointment booking
        $this->initializeAppointmentBooking();

        // Reopening a visit whose consultation is already saved: load it, as History → Open would,
        // so refraction and prescription can be saved straight away. The file still opens on History.
        $visitConsultationId = Consultations::where('clearance_id', $clearance->id)->where('patient_id', $this->patient->id)->value('id');
        if ($visitConsultationId) {
            $this->editConsultation($visitConsultationId);
            $this->activeTab = 'history';
        } elseif (LicenseService::has(Feature::VITALS)) {
            // A technician often takes IOP at check-in: carry today's reading into a fresh consultation
            // so the doctor confirms rather than re-enters it. They can still override.
            $vital = \App\Models\Vital::where('patient_id', $this->patient->id)
                ->whereDate('recorded_at', now()->toDateString())->latest('id')->first();
            if ($vital && ($vital->iop_od !== null || $vital->iop_os !== null)) {
                $this->state = (array) $this->state + self::BLANK_STATE;
                $fmt = fn ($v) => rtrim(rtrim(number_format((float) $v, 1), '0'), '.');
                if ($vital->iop_od !== null && ($this->state['IOPOD'] ?? '') === '') $this->state['IOPOD'] = $fmt($vital->iop_od);
                if ($vital->iop_os !== null && ($this->state['IOPOS'] ?? '') === '') $this->state['IOPOS'] = $fmt($vital->iop_os);
            }
        }
    }

    /**
     * The doctor's "next routine eye exam due" date. When the clinic has the recall text
     * switched on, the patient is texted ahead of it (FollowUpSms) unless already booked.
     */
    public function saveNextExamDue(): void
    {
        $this->validate(['nextExamDueOn' => ['nullable', 'date', 'after:today']],
            ['nextExamDueOn.after' => 'Choose a date after today.', 'nextExamDueOn.date' => 'Choose a valid date.']);
        app(\App\Services\ClinicAccessService::class)->assertWritable();

        $due = $this->nextExamDueOn ?: null;
        $this->patient->forceFill(['next_exam_due_on' => $due])->save();
        $this->dispatch('notify', ...['type' => 'success', 'message' => $due
            ? 'Next eye exam due '.\Illuminate\Support\Carbon::parse($due)->format('d M Y').'.'
            : 'Next eye exam date cleared.']);
    }

    public function setNextExamIn(int $months): void
    {
        abort_unless(in_array($months, [3, 6, 12, 24], true), 422);
        $this->nextExamDueOn = today()->addMonthsNoOverflow($months)->toDateString();
        $this->saveNextExamDue();
    }

    public function clearNextExamDue(): void
    {
        $this->nextExamDueOn = null;
        $this->saveNextExamDue();
    }
    
    public function dehydrate(): void
    {
        // An empty PHP array reaches the browser as a JS array, which silently drops the
        // named examination keys Alpine writes to it, so the next request wipes them.
        $this->state = (array) $this->state + self::BLANK_STATE;
    }

    public function getCanStartConsultationProperty()
    {
        if (!$this->clearance) {
            return false;
        }
        
        return $this->clearance->payment_status === 'Paid'
               && $this->clearance->doctor_status === false;
    }

    /**
     * Why a new consultation cannot be written here, or null when it can (or a saved visit is open).
     * A new visit needs today's service request, paid and not used yet; otherwise the page only shows
     * and edits earlier records. Checked again when saving, so the form can't be used around it.
     *
     * @return array{title: string, body: string}|null
     */
    public function getNewVisitBlockProperty(): ?array
    {
        return $this->isEditMode ? null : $this->newVisitBlockReason();
    }

    /** True when today's paid, unused service request allows a new consultation to be started. */
    public function getCanStartNewVisitProperty(): bool
    {
        return $this->newVisitBlockReason() === null;
    }

    /** The visit the tabs are working on (opened, or just saved), for the header beside the tabs. */
    public function getCurrentVisitProperty(): ?Consultations
    {
        if (! $this->consultationID) {
            return null;
        }
        if ($this->consultation && (int) $this->consultation->id === (int) $this->consultationID) {
            return $this->consultation->loadMissing('user:id,name');
        }

        return Consultations::with('user:id,name')->where('patient_id', $this->patient->id)->find($this->consultationID);
    }

    /** The latest visits offered by Switch visit, so a tab can change visit without going back to History. */
    public function getRecentVisitsProperty(): \Illuminate\Support\Collection
    {
        return Consultations::chart($this->patient->id)->with('branch:id,name')
            ->latest()->limit(8)->get(['id', 'created_at', 'branch_id', 'clearance_id']);
    }

    /**
     * Opens another visit from the header's Switch visit list and stays on the same tab
     * (History goes to Consultation). Locks and correction rules are the same as History → Open.
     */
    public function switchVisit(int $consultationId): void
    {
        $tab = $this->activeTab;
        $this->editConsultation($consultationId);
        if ($tab === 'refraction') {
            $this->loadRefractionData($consultationId);
        } elseif (in_array($tab, ['prescription', 'bills'], true)) {
            $this->activeTab = $tab;
            if ($tab === 'prescription') $this->loadManagementNote();
        }
    }

    /** Why a new consultation cannot be started from this file's service request, or null when it can. */
    private function newVisitBlockReason(): ?array
    {
        $clearance = $this->clearance;
        if (! $clearance) {
            return ['title' => 'No service request', 'body' => 'This patient has no service request to see the doctor. Ask the front desk to register one to start a new consultation.'];
        }
        $date = $clearance->clearance_date ? \Carbon\Carbon::parse($clearance->clearance_date) : $clearance->created_at;
        if ($date && ! $date->isToday()) {
            return ['title' => 'No service request today', 'body' => 'This page was opened from the visit of '.$date->format('j M Y').'. A new consultation needs a service request for today: ask the front desk to register one. Earlier visits can still be opened from Previous Visits.'];
        }
        if ($clearance->payment_status !== 'Paid') {
            return ['title' => 'Waiting for payment', 'body' => 'Today\'s service request has not been paid yet. The consultation opens as soon as the front desk takes the payment.'];
        }
        if ($clearance->doctor_status || Consultations::where('clearance_id', $clearance->id)->exists()) {
            return ['title' => 'Today\'s visit is already recorded', 'body' => 'This service request already has its consultation. Open it from Previous Visits to edit it, or ask the front desk for a new request.'];
        }

        return null;
    }

    /** Hours after which nobody, the doctor who recorded it included, edits a visit; later changes are addenda. */
    public const EDIT_HOURS = 24;

    public function getConsultationFieldsLockedProperty(): bool
    {
        if (!$this->isEditMode || !$this->consultation) {
            return false;
        }

        return (int) $this->consultation->user_id !== (int) Auth::id()
            || $this->visitPastEditWindow();
    }

    private function visitPastEditWindow(): bool
    {
        return (bool) $this->consultation?->created_at?->lt(now()->subHours(self::EDIT_HOURS));
    }



    public function getConsultationEditLockReasonProperty(): ?string
    {
        if (!$this->consultationFieldsLocked) {
            return null;
        }

        // Age first: past 24 hours it is locked for everyone, the doctor who recorded it included.
        if ($this->visitPastEditWindow()) {
            return 'This visit was recorded more than 24 hours ago, so nobody can edit it now, the doctor who recorded it included.';
        }

        return 'Only the doctor who created this consultation can edit the clinical fields, and only within 24 hours.';
    }

    /** The refraction saved on the open consultation, if any. */
    private function savedRefraction(): ?Refractions
    {
        return $this->consultationID
            ? Refractions::with('user:id,name')->where('consultation_id', $this->consultationID)->first()
            : null;
    }

    /**
     * How the open consultation's refraction can be saved: 'new' (none yet: anyone recording it, under their
     * name), 'edit' (its author, within Refractions::FREE_EDIT_HOURS), 'correction' (anyone else, or later:
     * needs a reason and keeps the old values) or 'locked' (a spectacle order was made from it).
     */
    public function getRefractionModeProperty(): ?string
    {
        if (!$this->consultationID) return null;
        $refraction = $this->savedRefraction();
        if (!$refraction) return 'new';
        // Editable until glasses made from it go to the lab; an order still waiting takes the new values.
        if (LensOrder::lockingRefraction($refraction->id)) return 'locked';

        return $refraction->editableFreelyBy(Auth::id()) ? 'edit' : 'correction';
    }

    /** Earlier corrections of the open consultation's refraction, newest first. */
    public function getRefractionCorrectionsProperty(): \Illuminate\Support\Collection
    {
        $refraction = $this->savedRefraction();

        return $refraction ? $refraction->corrections()->with('user:id,name')->get() : collect();
    }

    /** Who saved the refraction and when, for the correction note. */
    public function getRefractionAuthorLineProperty(): ?string
    {
        $refraction = $this->savedRefraction();
        if (!$refraction) return null;

        return 'Saved by ' . ($refraction->user?->name ?? 'a former staff member') . ' on ' . $refraction->created_at?->format('d M Y, h:i A') . '.';
    }

    public function getGroupedClinicalAddendaProperty()
    {
        if (!$this->consultation || !$this->consultation->relationLoaded('addenda')) {
            return collect();
        }

        return self::groupAddenda($this->consultation->addendaOf(ConsultationNote::CLINICAL));
    }

    /** Management addenda shown as the clinical ones: one person's addenda within 24 hours read as one entry. */
    public function getGroupedManagementAddendaProperty()
    {
        return self::groupAddenda($this->managementAddenda);
    }

    /**
     * Addenda grouped per author: those written within 24 hours of the author's first one in the group
     * become one entry (started_at – ended_at), newest entry first.
     */
    private static function groupAddenda($addenda)
    {
        $groups = collect();

        $addenda->sortBy('created_at')
            ->groupBy(function ($addendum) {
                return $addendum->user_id ?: 'deleted-user-' . $addendum->id;
            })
            ->each(function ($authorAddenda) use ($groups) {
                $currentGroup = null;

                foreach ($authorAddenda as $addendum) {
                    $outsideWindow = !$currentGroup
                        || $currentGroup['started_at']->diffInSeconds($addendum->created_at) >= 86400;

                    if ($outsideWindow) {
                        if ($currentGroup) {
                            $groups->push($currentGroup);
                        }

                        $currentGroup = [
                            'user' => $addendum->user,
                            'started_at' => $addendum->created_at->copy(),
                            'ended_at' => $addendum->created_at->copy(),
                            'addenda' => collect(),
                        ];
                    }

                    $currentGroup['addenda']->push($addendum);
                    $currentGroup['ended_at'] = $addendum->created_at->copy();
                }

                if ($currentGroup) {
                    $groups->push($currentGroup);
                }
            });

        return $groups->sortByDesc('ended_at')->values();
    }

    public function switchTab($tab)
    {
        // Clinical documents come with Feature::CLINICAL_DOCUMENTS.
        // Scans uploaded before a downgrade stay viewable; uploading new ones needs the feature.
        if ($tab === 'bills' && !LicenseService::has(Feature::CLINICAL_DOCUMENTS) && $this->patientDocumentCount === 0) return;
        $previousTab = $this->activeTab;
        $leavingRefraction = $this->activeTab === 'refraction' && $tab !== 'refraction';
        // Going back to Consultation when no new visit can be started: open the visit being worked on
        // (just saved, or the one this request already has) instead of the "already recorded" lock.
        if ($tab === 'consultation' && ! $this->isEditMode && $this->newVisitBlockReason() !== null) {
            $visitId = $this->consultationID
                ?: Consultations::where('clearance_id', $this->clearance->id)->where('patient_id', $this->patient->id)->value('id');
            if ($visitId) {
                $this->reopenVisit((int) $visitId);
            }
        }
        if ($tab === 'refraction' && $this->consultationID) {
            $this->loadRefractionData($this->consultationID);
        }
        if ($tab === 'prescription') {
            $this->loadManagementNote();
        }
        // Redesigned Clinical Documents: uploads go with the open visit unless another is picked.
        if ($tab === 'bills' && blank($this->documentConsultationId) && $this->consultationID && ! $this->folderClassic()) {
            $this->documentConsultationId = (string) $this->consultationID;
        }
        
        $this->activeTab = $tab;
        $this->resetPage();
        $this->resetPage('documentsPage');
        if ($leavingRefraction) $this->dispatch('refraction-form-clean');

        if ($tab === 'consultation') {
            $this->dispatch('init-odq-select');
            $this->dispatch('sync-odq-select', ...[
                'values' => $this->normalizeOdq($this->state['odq'] ?? []),
            ]);
        }

        if ($tab === 'history') {
            $this->dispatch('render-clinical-trend-charts');
        }

        if ($previousTab === 'prescription' && $tab !== 'prescription') {
            $this->lensProducts = [];
            $this->searchResults = [];
            $this->selectedProduct = null;
            $this->productSearch = '';
        }
    }

    public function toggleConsultationHistory()
    {
        $this->consultationHistoryExpanded = !$this->consultationHistoryExpanded;
    }

    public function resetForm()
    {
        $this->state = self::BLANK_STATE;
        $this->isEditMode = false;
        $this->consultation = null;
        $this->consultationID = null;
        $this->refractionLoadedFor = null;
        $this->clinicalAddendum = '';
        $this->managementNote = '';
        $this->resetValidation();
        $this->productsList = [];
        $this->outsideDrugs = [];
        $this->refractionLensProductId = null;
        $this->releasedLensCartIds = [];
        $this->resetProductForm();
        $this->showAppointmentSection = false;
        $this->resetAppointmentForm();
        $this->appointmentPatientId = $this->patient?->id;
        $this->appointmentSelectedPatientName = $this->patient?->name ?? '';
        $this->appointmentTitle = 'Follow-up Visit';
        $this->appointmentRecallCategory = 'Routine Review';
        $this->appointmentReminderChannel = $this->whatsAppReminderAvailable ? 'whatsapp' : ($this->smsReminderAvailable ? 'sms' : 'none');
    }

    public function resetProductForm()
    {
        $this->selectedProductId = null;
        $this->productQuantity = null;
        $this->productPrice = null;
        $this->productSearch = '';
        $this->searchResults = [];
        $this->outOfStockResults = [];
        $this->selectedProduct = null;
        $this->editingFrequencyIndex = null;
        $this->resetValidation(['selectedProductId', 'productQuantity', 'productPrice']);
    }

    public function uploadPatientDocument()
    {
        abort_if(!LicenseService::has(Feature::CLINICAL_DOCUMENTS), 403);
        $this->validate([
            'documentFiles' => 'required|array|min:1|max:10',
            'documentFiles.*' => 'file|'.\App\Support\UploadLimits::rule().'|mimes:jpg,jpeg,png,pdf,doc,docx',
            'documentType' => 'required|in:fundus_photo,oct,visual_field,topography,referral_letter,lab_result,other',
            'documentEye' => 'nullable|in:OD,OS,OU',
            'documentTitle' => 'nullable|string|max:150',
            'documentNotes' => 'nullable|string|max:1000',
            'documentConsultationId' => 'nullable|exists:consultations,id',
        ]);

        $uploadedCount = 0;
        $failedNames = [];

        foreach ($this->documentFiles as $index => $file) {
            $disk = PatientDocument::uploadDisk();
            // A bucket that can't be reached returns false (or throws): never save a record without its file.
            try {
                $path = $file->store(\App\Support\Tenancy\TenantStorage::patientDocuments($this->patient), $disk);
            } catch (\Throwable $e) {
                report($e);
                $path = false;
            }
            if (!$path) {
                $failedNames[] = $file->getClientOriginalName();
                continue;
            }
            // No title typed: "OCT · OD · 10 Dec 2026" (type, eye, date).
            $baseTitle = $this->documentTitle ?: implode(' · ', array_filter([
                $this->documentTypeLabel($this->documentType), $this->documentEye ?: null, now()->format('j M Y'),
            ]));
            $title = count($this->documentFiles) > 1
                ? $baseTitle . ' ' . ($index + 1)
                : $baseTitle;

            $document = PatientDocument::create([
                'patient_id' => $this->patient->id,
                'consultation_id' => $this->documentConsultationId ?: null,
                'uploaded_by' => Auth::id(),
                'document_type' => $this->documentType,
                'eye' => $this->documentEye ?: null,
                'title' => $title,
                'notes' => $this->documentNotes ?: null,
                'file_path' => $path,
                'storage_disk' => $disk,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getMimeType(),
                'file_size' => $file->getSize(),
            ]);

            AuditTrail::record(
                'document.uploaded',
                'Uploaded patient document: ' . $document->title,
                $document,
                [],
                ['document_type' => $document->document_type, 'title' => $document->title],
                $this->patient->id
            );

            $uploadedCount++;
        }
        $this->patientDocumentCount += $uploadedCount;

        $this->reset(['documentFiles', 'documentTitle', 'documentNotes', 'documentConsultationId', 'documentEye']);
        // The redesigned tab files the next upload under the open visit again; the classic one starts at "General".
        if (! $this->folderClassic() && $this->consultationID) {
            $this->documentConsultationId = (string) $this->consultationID;
        }
        $this->documentType = 'fundus_photo';
        $this->documentUploadKey++;
        $this->resetValidation(['documentFiles', 'documentFiles.*', 'documentType', 'documentTitle', 'documentNotes', 'documentConsultationId']);

        if ($failedNames) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => ($uploadedCount ? $uploadedCount . ' document(s) uploaded, but ' : '')
                . 'these could not be saved: ' . implode(', ', $failedNames) . '. Please try again; if it keeps failing, tell your administrator.']);
            return;
        }

        $this->dispatch('notify', ...['type' => 'success', 'message' => $uploadedCount . ' document(s) uploaded successfully.']);
    }

    public function deletePatientDocument($documentId)
    {
        abort_unless(\App\Support\Access\Access::can('records.delete'), 403);

        $document = PatientDocument::where('patient_id', $this->patient->id)->findOrFail($documentId);
        $oldValues = $document->only(['document_type', 'title', 'file_path']);

        Storage::disk($document->storage_disk)->delete($document->file_path);
        $document->delete();
        $this->patientDocumentCount = max(0, $this->patientDocumentCount - 1);

        AuditTrail::record(
            'document.deleted',
            'Deleted patient document: ' . ($oldValues['title'] ?? 'Untitled'),
            null,
            $oldValues,
            [],
            $this->patient->id
        );

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Document deleted successfully.']);
    }

    private function documentTypeLabel($type): string
    {
        return [
            'fundus_photo' => 'Fundus Photo',
            'oct' => 'OCT',
            'visual_field' => 'Visual Field',
            'topography' => 'Topography',
            'referral_letter' => 'Referral Letter',
            'lab_result' => 'Lab Result',
            'other' => 'Other Document',
        ][$type] ?? 'Document';
    }

   
    public function toggleAppointmentSection()
    {
        $this->showAppointmentSection = !$this->showAppointmentSection;
        
        if ($this->showAppointmentSection && $this->patient) {
            // Auto-prefill patient when opening
            $this->appointmentPatientId = $this->patient->id;
            $this->appointmentSelectedPatientName = $this->patient->name;
            $this->appointmentTitle = 'Follow-up Visit';
            $this->appointmentRecallCategory = 'Routine Review';
            $this->appointmentReminderChannel = $this->defaultReminderChannel();
        }
    }



    /** Follow-up reason typed by the doctor when "Other" is chosen (13 Dec 2026). */
    public string $appointmentOtherReason = '';

    /** "Other" + typed text → the typed text becomes the appointment's reason. False when the text is missing. */
    private function applyOtherAppointmentReason(): bool
    {
        if ($this->appointmentTitle !== 'Other') {
            return true;
        }
        $this->validate(['appointmentOtherReason' => 'required|string|min:3|max:100'],
            ['appointmentOtherReason.required' => 'Type the reason for the follow-up.'], ['appointmentOtherReason' => 'reason']);
        $this->appointmentTitle = trim($this->appointmentOtherReason);

        return true;
    }

    public function bookAppointmentFromConsultation()
{
    // Appointments come with the plan (Standard and up); a downgraded clinic keeps its booked ones but books no new.
    if (!LicenseService::has(Feature::APPOINTMENTS)) {
        $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Appointments are not included in your plan.']);
        return;
    }

    // Validate appointment data
    $this->validate([
        'appointmentTitle' => 'required|string|min:3',
        'appointmentRecallCategory' => 'nullable|string|max:100',
        'appointmentScheduledAt' => 'required|date|after_or_equal:today',
        'appointmentPatientId' => 'required|exists:patients,id',
        'appointmentReminderChannel' => ['required', \Illuminate\Validation\Rule::in($this->availableReminderChannels())],
    ], [
        'appointmentTitle.required' => 'Please enter a reason for the appointment',
        'appointmentScheduledAt.required' => 'Please select a date and time',
        'appointmentScheduledAt.after_or_equal' => 'Appointment date must be today or in the future',
    ]);

    if ($this->doctorHasAppointmentConflict($this->appointmentScheduledAt)) {
        $this->addError('appointmentScheduledAt', 'This clinician already has an appointment near the selected time.');
        return;
    }

    if (! $this->applyOtherAppointmentReason()) {
        return;
    }

    try {
        // Create appointment
        $appointment = \App\Models\Appointments::create([
            'patient_id' => $this->appointmentPatientId,
            'doctor_id' => Auth::id(),
            'user_id' => Auth::id(),
            'title' => $this->appointmentTitle,
            'recall_category' => $this->appointmentRecallCategory ?: $this->appointmentTitle,
            'scheduled_at' => Carbon::parse($this->appointmentScheduledAt),
            'notes' => $this->appointmentNotes,
            'reminder_channel' => $this->appointmentReminderChannel ?: 'whatsapp',
            'reminder_status' => 'not_sent',
            // Agreed with the patient in the room, so reception need not call to confirm it.
            'status' => 'Confirmed',
        ]);

        // The same booking confirmation reception sends ("WhatsApp" bookings skip the SMS).
        app(\App\Services\Messaging\AppointmentNotifier::class)->confirmed($appointment, sendSms: $appointment->reminder_channel !== 'whatsapp');

        // SUCCESS - Show notification
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Appointment scheduled for ' . Carbon::parse($this->appointmentScheduledAt)->format('M d, Y \a\t h:i A')]);

        // Reset ONLY appointment form fields (NOT entire form)
        $this->appointmentTitle = null;
    $this->appointmentOtherReason = '';
        $this->appointmentOtherReason = '';
        $this->appointmentRecallCategory = null;
        $this->appointmentScheduledAt = null;
        $this->appointmentNotes = null;
            $this->appointmentReminderChannel = $this->defaultReminderChannel();
        $this->appointmentPatientSearch = '';
        $this->appointmentSearchablePatients = [];
        $this->editingAppointmentId = null;
        $this->isEditingAppointment = false;

        // Close the appointment section
        $this->showAppointmentSection = false;

        // Emit event
        $this->dispatch('appointmentCreated', $appointment->id);

        // Log success
        \Log::info('Appointment created successfully', [
            'appointment_id' => $appointment->id,
            'patient_id' => $this->appointmentPatientId,
        ]);

    } catch (\Exception $e) {
        $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to create appointment: ' . $e->getMessage()]);
        \Log::error('Appointment Booking Error', [
            'error' => $e->getMessage(),
        ]);
    }
    

}

/**
 * Update existing appointment
 * ⭐⭐⭐ GUARANTEED TO STAY ON CONSULTATION TAB ⭐⭐⭐
 */
public function updateAppointment()
{
    // Validate appointment data
    $this->validate([
        'appointmentTitle' => 'required|string|min:3',
        'appointmentRecallCategory' => 'nullable|string|max:100',
        'appointmentScheduledAt' => 'required|date|after_or_equal:today',
        'appointmentPatientId' => 'required|exists:patients,id',
        'appointmentReminderChannel' => ['required', \Illuminate\Validation\Rule::in($this->availableReminderChannels())],
    ], [
        'appointmentTitle.required' => 'Please enter a reason for the appointment',
        'appointmentScheduledAt.required' => 'Please select a date and time',
        'appointmentScheduledAt.after_or_equal' => 'Appointment date must be today or in the future',
    ]);

    if ($this->doctorHasAppointmentConflict($this->appointmentScheduledAt, $this->editingAppointmentId)) {
        $this->addError('appointmentScheduledAt', 'This clinician already has an appointment near the selected time.');
        return;
    }

    if (! $this->applyOtherAppointmentReason()) {
        return;
    }

    try {
        $appointment = \App\Models\Appointments::where('patient_id', $this->patient->id)
            ->findOrFail($this->editingAppointmentId);
        
        // Update appointment
        $appointment->update([
            'patient_id' => $this->appointmentPatientId,
            'doctor_id' => Auth::id(),
            'title' => $this->appointmentTitle,
            'recall_category' => $this->appointmentRecallCategory ?: $this->appointmentTitle,
            'scheduled_at' => Carbon::parse($this->appointmentScheduledAt),
            'notes' => $this->appointmentNotes,
            'reminder_channel' => $this->appointmentReminderChannel ?: 'whatsapp',
        ]);

        // SUCCESS - Show notification
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Appointment updated for ' . Carbon::parse($this->appointmentScheduledAt)->format('M d, Y \a\t h:i A')]);

        // Reset ONLY appointment form fields (NOT entire form)
        $this->appointmentTitle = null;
    $this->appointmentOtherReason = '';
        $this->appointmentOtherReason = '';
        $this->appointmentRecallCategory = null;
        $this->appointmentScheduledAt = null;
        $this->appointmentNotes = null;
            $this->appointmentReminderChannel = $this->defaultReminderChannel();
        $this->appointmentPatientSearch = '';
        $this->appointmentSearchablePatients = [];
        $this->editingAppointmentId = null;
        $this->isEditingAppointment = false;

        // Close the appointment section
        $this->showAppointmentSection = false;

        // Emit event
        $this->dispatch('appointmentUpdated', $appointment->id);

        // Log success
        \Log::info('Appointment updated successfully', [
            'appointment_id' => $appointment->id,
        ]);

    } catch (\Exception $e) {
        $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to update appointment: ' . $e->getMessage()]);
        \Log::error('Appointment Update Error', [
            'error' => $e->getMessage(),
        ]);
    }
    
    // ⭐ NO REDIRECT - Stay on current tab
}

/**
 * Cancel appointment editing
 * ⭐ DOES NOT CHANGE activeTab ⭐
 */
public function cancelAppointmentEdit()
{
    $this->appointmentTitle = null;
    $this->appointmentOtherReason = '';
    $this->appointmentRecallCategory = null;
    $this->appointmentScheduledAt = null;
    $this->appointmentNotes = null;
            $this->appointmentReminderChannel = $this->defaultReminderChannel();
    $this->appointmentPatientSearch = '';
    $this->appointmentSearchablePatients = [];
    $this->editingAppointmentId = null;
    $this->isEditingAppointment = false;
    $this->showAppointmentSection = false;
   
}

public function getPatientAppointmentsProperty()
{
    if (!$this->patient) {
        return collect();
    }

    return Appointments::where('patient_id', $this->patient->id)
        ->where('scheduled_at', '>=', now()->startOfDay())
        ->whereNotIn('status', ['Seen', 'Missed', 'Done', 'Cancelled', 'Canceled'])
        ->orderBy('scheduled_at')
        ->get();
}

public function editAppointment($appointmentId)
{
    $appointment = Appointments::where('patient_id', $this->patient->id)
        ->findOrFail($appointmentId);

    $this->editingAppointmentId = $appointment->id;
    $this->isEditingAppointment = true;
    $this->showAppointmentSection = true;
    $this->appointmentPatientId = $appointment->patient_id;
    $this->appointmentSelectedPatientName = $this->patient->name;
    $this->appointmentTitle = $appointment->title;
    $this->appointmentOtherReason = '';
    if ($appointment->title && ! in_array($appointment->title, $this->appointmentReasons, true)) {
        $this->appointmentTitle = 'Other';
        $this->appointmentOtherReason = $appointment->title;
    }
    $this->appointmentRecallCategory = $appointment->recall_category;
    $this->appointmentScheduledAt = Carbon::parse($appointment->scheduled_at)->format('Y-m-d\TH:i');
    $this->appointmentNotes = $appointment->notes;
    $this->appointmentReminderChannel = $appointment->reminder_channel ?: 'whatsapp';
    $this->resetValidation();
}

public function deleteAppointment($appointmentId)
{
    $appointment = Appointments::where('patient_id', $this->patient->id)
        ->findOrFail($appointmentId);
    $oldValues = $appointment->only(['title', 'scheduled_at', 'status', 'notes']);

    $appointment->delete();

    AuditTrail::record(
        'appointment.deleted',
        'Deleted appointment #' . $appointmentId,
        null,
        $oldValues,
        [],
        $this->patient->id
    );

    if ((int) $this->editingAppointmentId === (int) $appointmentId) {
        $this->cancelAppointmentEdit();
    }

    $this->dispatch('notify', ...['type' => 'success', 'message' => 'Appointment deleted successfully.']);
}





    public function updatedProductSearch($value)
    {
        $term = trim((string) $value);
        if ($this->activeTab === 'prescription' && mb_strlen($term) >= 2) {
            $this->searchResults = Product::query()
                ->inActiveCategory()
                ->select(['id', 'category_id', 'name', 'batch_number', 'quantity', 'made_to_order', 'selling_price'])
                ->with('category:id,name')
                ->where(function ($query) use ($term) {
                    $likeTerm = '%' . addcslashes($term, '%_\\') . '%';
                    $query->where('name', 'like', $likeTerm)
                        ->orWhere('batch_number', 'like', $likeTerm);
                })
                ->inStock()
                ->orderBy('name')
                ->limit(25)
                ->get();
            $this->outOfStockResults = Product::query()
                ->inActiveCategory()
                ->select(['id', 'category_id', 'name', 'selling_price'])
                // The drug categories, as Product::isDrugCategory() reads them.
                ->whereHas('category', fn ($c) => $c->where(fn ($q) => $q->where('type', 'drug')->orWhereIn('name', ['Drug', 'Drugs', 'Medication', 'Medications'])))
                ->where('name', 'like', '%' . addcslashes($term, '%_\\') . '%')
                ->stocked()->where('quantity', '<=', 0)
                ->orderBy('name')
                ->limit(5)
                ->get();
        } else {
            $this->searchResults = [];
            $this->outOfStockResults = [];
        }
    }

    /**
     * Puts a drug on the prescription for the patient to buy at a pharmacy: an out-of-stock product
     * (by id) or, with no id, the name typed in the search. It is not billed or taken from stock.
     */
    /**
     * A drug matching the patient's allergy or resistance alert (owner switch on) waits here until the
     * doctor chooses another or adds it anyway with a reason. ['action', 'product_id', 'name', 'search', 'matches'].
     */
    #[\Livewire\Attributes\Locked]
    public ?array $alertWarning = null;
    public string $alertOverrideReason = '';
    /** Set only while re-running the add after the doctor gave a reason. */
    private bool $alertOverridden = false;

    /** False (and the warning shown) when the drug matches an active allergy / resistance alert. */
    private function passesAlertCheck(string $action, string $name, ?int $productId): bool
    {
        if ($this->alertOverridden || ! $this->patient) {
            return true;
        }
        $matches = \App\Support\Clinical\PatientAlerts::drugMatches($this->patient->id, $name);
        if ($matches->isEmpty()) {
            return true;
        }
        $this->alertWarning = [
            'action' => $action, 'product_id' => $productId, 'name' => $name, 'search' => (string) $this->productSearch,
            'matches' => $matches->map(fn ($a) => $a->shortLabel())->all(),
        ];
        $this->alertOverrideReason = '';
        $this->resetValidation('alertOverrideReason');

        return false;
    }

    public function dismissAlertWarning(): void
    {
        $this->alertWarning = null;
        $this->alertOverrideReason = '';
        $this->resetValidation('alertOverrideReason');
    }

    /** "Add anyway": the reason goes in the audit trail, then the drug is added as asked. */
    public function confirmAlertOverride(): void
    {
        $warning = $this->alertWarning;
        if (! $warning) {
            return;
        }
        $this->validate(['alertOverrideReason' => 'required|string|min:3|max:255'], [], ['alertOverrideReason' => 'reason']);

        AuditTrail::record('patient.alert_overridden', 'Prescribed '.$warning['name'].' despite '.implode(', ', $warning['matches']),
            $this->patient, [], ['drug' => $warning['name'], 'alerts' => $warning['matches'], 'reason' => trim($this->alertOverrideReason),
                'consultation_id' => $this->consultationID], $this->patient->id);

        $this->alertWarning = null;
        $this->alertOverrideReason = '';
        $this->alertOverridden = true;
        try {
            if ($warning['action'] === 'outside') {
                $this->productSearch = $warning['search'];
                $this->addOutsideDrug($warning['product_id']);
            } else {
                $this->selectProduct($warning['product_id']);
            }
        } finally {
            $this->alertOverridden = false;
        }
    }

    public function addOutsideDrug(?int $productId = null): void
    {
        $product = $productId ? Product::find($productId) : null;
        $name = trim($product?->name ?? Str::squish((string) $this->productSearch));
        if ($name === '' || mb_strlen($name) < 2) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Type the drug name first.']);
            return;
        }
        $name = mb_substr($name, 0, 200);
        if (! $this->passesAlertCheck('outside', $name, $product?->id)) {
            return;
        }

        if (collect($this->outsideDrugs)->contains(fn ($d) => mb_strtolower($d['name']) === mb_strtolower($name))) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => $name . ' is already on the list to buy outside.']);
            return;
        }

        $this->outsideDrugs[] = [
            'id' => null, 'product_id' => $product?->id, 'name' => $name, 'prescribed_by' => Auth::id(),
            'eye' => $this->defaultEye($form = $product?->dosage_form ?? DosageForm::guess($name)), 'frequency' => null, 'duration_value' => null, 'duration_unit' => 'days',
            'instructions' => null, 'taper' => false, 'dosage_form' => $form?->value, 'dose' => $form?->defaultDose(), 'meal_timing' => null,
        ];
        $this->productSearch = '';
        $this->searchResults = [];
        $this->outOfStockResults = [];
    }

    public function removeOutsideDrug(int $index): void
    {
        unset($this->outsideDrugs[$index]);
        $this->outsideDrugs = array_values($this->outsideDrugs);
    }

    private function loadOutsideDrugs(): void
    {
        $this->outsideDrugs = $this->consultationID
            ? \App\Models\OutsidePrescription::withoutGlobalScope('branch')->where('consultation_id', $this->consultationID)
                ->where('patient_id', $this->patient->id)->orderBy('id')->get()
                ->map(fn ($rx) => $rx->only(['id', 'product_id', 'name', 'eye', 'frequency', 'duration_value', 'duration_unit', 'instructions', 'taper', 'dosage_form', 'dose', 'meal_timing', 'prescribed_by']))
                ->all()
            : [];
        $this->loadedOutsideIds = array_values(array_filter(array_column($this->outsideDrugs, 'id')));
    }

    /** Writes the outside drugs to the consultation: updates kept rows, adds new ones, deletes the removed. */
    private function syncOutsideDrugs(Consultations $consultation): void
    {
        $existing = \App\Models\OutsidePrescription::withoutGlobalScope('branch')->where('consultation_id', $consultation->id)->get()->keyBy('id');
        $kept = [];

        foreach ($this->outsideDrugs as $index => $drug) {
            $values = [
                'name' => mb_substr(trim($drug['name']), 0, 200),
                'eye' => $this->lineEye($drug),
                'frequency' => $drug['frequency'] ?: null,
                'duration_value' => ($drug['duration_unit'] ?? null) === 'until_finished' ? null : ((int) ($drug['duration_value'] ?? 0) ?: null),
                'duration_unit' => $drug['duration_unit'] ?: null,
                'instructions' => DrugInstructions::clean($drug['instructions'] ?? null),
                'taper' => (bool) ($drug['taper'] ?? false),
            ] + $this->formFields($drug);
            $row = !empty($drug['id']) ? $existing->get($drug['id']) : null;
            if ($row) {
                $row->update($values);
            } else {
                $row = \App\Models\OutsidePrescription::create($values + [
                    'patient_id' => $consultation->patient_id, 'consultation_id' => $consultation->id,
                    'product_id' => $drug['product_id'] ?? null, 'prescribed_by' => Auth::id(),
                ]);
                $this->outsideDrugs[$index]['id'] = $row->id;
            }
            $kept[] = $row->id;
        }

        \App\Models\OutsidePrescription::withoutGlobalScope('branch')->where('consultation_id', $consultation->id)
            ->whereNotIn('id', $kept)->whereIn('id', $this->loadedOutsideIds)->delete();
        $this->loadedOutsideIds = array_values(array_unique($kept));
    }

    public function selectProduct($productId)
    {
        $product = Product::with('category')->find($productId);
        
        if (!$product) {
            return;
        }

        if (!$product->canSupply()) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Product out of stock']);
            return;
        }

        if (! $this->passesAlertCheck('stock', $product->name, $product->id)) {
            return;
        }

        $existingIndex = collect($this->productsList)->search(
            fn($item) => $item['product_id'] == $product->id && !$this->isLockedPrescriptionItem($item)
        );

        if ($existingIndex !== false) {
            if (!$this->isLockedPrescriptionItem($this->productsList[$existingIndex])) {
                $currentQty = $this->productsList[$existingIndex]['quantity'];
                $newQty = $currentQty + 1;
                $availableQuantity = $this->availableQuantityForPrescriptionItem($this->productsList[$existingIndex]);
                
                if ($newQty > $availableQuantity) {
                    $this->dispatch('notify', ...['type' => 'error', 'message' => "Only {$availableQuantity} units available in stock"]);
                    return;
                }

                $this->productsList[$existingIndex]['quantity'] = $newQty;
                $this->productsList[$existingIndex]['total'] = $newQty * $this->productsList[$existingIndex]['price'];
            } else {
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'Product already sold or dispensed. Cannot modify.']);
            }
        } else {
            $isDrug = $this->isDrugProduct($product);
            $availableQuantity = $this->availableQuantityForPrescriptionItem(['product_id' => $product->id]);

            if ($availableQuantity < 1) {
                $this->dispatch('notify', ...['type' => 'error', 'message' => "Only {$availableQuantity} units available in stock"]);
                return;
            }

            $this->productsList[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'batch_number' => $product->batch_number ?? null,
                'category_name' => $product->category->name ?? null,
                'is_drug' => $isDrug,
                'quantity' => 1,
                'price' => $product->selling_price,
                'total' => $product->selling_price,
                'eye' => $isDrug ? $this->defaultEye($product->dosage_form) : null,
                'frequency' => null,
                'duration_value' => null,
                'duration_unit' => 'days',
                'instructions' => null,
                'taper' => false,
                'dosage_form' => $isDrug ? $product->dosage_form?->value : null,
                'pack_size' => $isDrug ? $product->pack_size : null,
                'dose' => $isDrug ? $product->dosage_form?->defaultDose() : null,
                'meal_timing' => null,
                'qty_manual' => false,
                'is_dispensed' => false,
                'purchased' => false,
                'added_by' => Auth::id(),
            ];
        }

        $this->productSearch = '';
        $this->searchResults = [];
    }

    /**
     * What the patient was prescribed before, newest first: earlier prescriptions here (cart items of other
     * consultations) and drugs from the clinic's previous software, matched to a product by name when one exists.
     */
    public function updatedSearchTerm(): void
    {
        $this->resetPage();
    }

    public function updatedHistoryFilter(): void
    {
        if (! in_array($this->historyFilter, ['', 'glaucoma', 'high_iop', 'rx', 'hide_empty'], true)) {
            $this->historyFilter = '';
        }
        $this->resetPage();
    }

    /**
     * The whole patient folder in its layout from before the Dec 2026 redesign: the person's own choice from the
     * folder's menu, else the clinic default (Settings → Prescribing).
     */
    public function folderClassic(): bool
    {
        // Until the platform switches the new folder on (Platform Admin → New UI), everyone keeps the classic one.
        if (! \App\Models\PlatformSetting::newPatientFolder()) {
            return true;
        }
        $mine = auth()->user()?->classic_patient_folder;

        return $mine !== null ? (bool) $mine : (bool) (Setting::getSettings()?->classic_patient_folder ?? false);
    }

    private function historyClassic(): bool
    {
        return $this->folderClassic();
    }

    /**
     * What the redesigned folder header and tab bar show: the main diagnosis (the latest visit that has one), the last
     * visit before the open one, and how far today's visit has got (consultation, refraction, Management items).
     */
    private function folderFacts(): array
    {
        $patientId = $this->patient->id;
        $withDiagnosis = Consultations::chart($patientId)->whereHas('diagnoses')->with('diagnoses:id,name')
            ->latest('created_at')->latest('id')->first(['id', 'created_at']);
        $lastVisit = $this->previousVisit;
        $refractionSaved = $this->consultationID
            ? Refractions::where('consultation_id', $this->consultationID)->exists()
            : false;

        return [
            'diagnoses' => $withDiagnosis ? $withDiagnosis->diagnoses->pluck('name')->take(2)->all() : [],
            'moreDiagnoses' => $withDiagnosis ? max(0, $withDiagnosis->diagnoses->count() - 2) : 0,
            'lastVisit' => $lastVisit,
            'consultationSaved' => (bool) $this->consultationID,
            'refractionSaved' => $refractionSaved,
            'managementItems' => count($this->productsList) + count($this->outsideDrugs),
        ];
    }

    /** "Classic layout" in the folder's menu: this person's own choice, kept for next time. */
    public function toggleClassicFolder(): void
    {
        $user = auth()->user();
        if (! $user || ! \App\Models\PlatformSetting::newPatientFolder()) {
            return;
        }
        $user->forceFill(['classic_patient_folder' => ! $this->folderClassic()])->save();
        $this->dispatch('notify', ...['type' => 'success', 'message' => $user->classic_patient_folder
            ? 'Classic layout on. Switch back any time from the ••• menu.'
            : 'New layout on. The classic one is still in the ••• menu.']);
    }

    /** What each listed visit prescribed (drugs, lenses, outside drugs), by consultation id, in two queries. */
    private function historyVisitItems(array $consultationIds): array
    {
        if ($consultationIds === []) return [];
        $items = [];
        Cart::withoutGlobalScope('branch')->whereIn('consultation_id', $consultationIds)->where('patient_id', $this->patient->id)
            ->with('product:id,name')->orderBy('id')->get()
            ->each(function ($cart) use (&$items) {
                $items[$cart->consultation_id][] = ['name' => $cart->product?->name ?? 'Product no longer listed', 'directions' => DrugCourse::directions($cart)];
            });
        \App\Models\OutsidePrescription::withoutGlobalScope('branch')->whereIn('consultation_id', $consultationIds)->where('patient_id', $this->patient->id)
            ->orderBy('id')->get()
            ->each(function ($rx) use (&$items) {
                $items[$rx->consultation_id][] = ['name' => $rx->name, 'directions' => DrugCourse::directions($rx), 'outside' => true];
            });

        return $items;
    }

    public function getPreviousMedicationsProperty(): \Illuminate\Support\Collection
    {
        if (!$this->patient) return collect();

        // Every branch of the clinic: the patient belongs to the clinic, not to the branch they were seen at.
        $branchId = app(\App\Support\Tenancy\TenantContext::class)->branchId();
        $own = $this->patientCarts()->whereNotNull('consultation_id')
            ->when($this->consultationID, fn ($q) => $q->where('consultation_id', '!=', $this->consultationID))
            ->with(['product:id,name', 'branch:id,name'])->latest()->limit(100)->get()
            ->map(fn ($cart) => [
                'key' => 'cart-' . $cart->id, 'source' => 'cart', 'id' => $cart->id, 'date' => $cart->created_at,
                'item' => $cart->product?->name ?? 'Product no longer listed', 'quantity' => $cart->quantity,
                'directions' => implode(' · ', array_filter([DrugCourse::directions($cart), DrugInstructions::line($cart->instructions, $cart->taper)])),
                'product_id' => $cart->product?->id, 'previous_software' => false,
                'branch' => $branchId && $cart->branch_id && (int) $cart->branch_id !== (int) $branchId ? $cart->branch?->name : null,
            ]);

        $outside = \App\Models\OutsidePrescription::withoutGlobalScope('branch')->where('patient_id', $this->patient->id)
            ->when($this->consultationID, fn ($q) => $q->where('consultation_id', '!=', $this->consultationID))
            ->with('branch:id,name')->latest()->limit(100)->get()
            ->map(fn ($rx) => [
                'key' => 'outside-' . $rx->id, 'source' => 'outside', 'id' => $rx->id, 'date' => $rx->created_at,
                'item' => $rx->name, 'quantity' => null,
                'directions' => implode(' · ', array_filter([DrugCourse::directions($rx), DrugInstructions::line($rx->instructions, $rx->taper)])),
                'product_id' => $rx->product_id, 'previous_software' => false, 'outside' => true,
                'branch' => $branchId && (int) $rx->branch_id !== (int) $branchId ? $rx->branch?->name : null,
            ]);

        $legacy = PatientLegacyMedication::where('patient_id', $this->patient->id)->orderByDesc('prescribed_on')->orderByDesc('id')->limit(100)->get();
        $products = \App\Support\LegacyMedicationProducts::forNames($legacy->pluck('item'));
        $previous = $legacy->map(fn ($med) => [
            'key' => 'legacy-' . $med->id, 'source' => 'legacy', 'id' => $med->id, 'date' => $med->prescribed_on,
            'item' => $med->item, 'quantity' => $med->quantity, 'directions' => (string) $med->note,
            'product_id' => $products[\App\Support\LegacyMedicationProducts::key($med->item)] ?? null, 'previous_software' => true, 'branch' => null,
        ]);

        return $own->concat($outside)->concat($previous)->sortByDesc(fn ($m) => $m['date']?->timestamp ?? 0)->values();
    }

    /** This patient's cart items in every branch of the clinic. */
    private function patientCarts()
    {
        return Cart::withoutGlobalScope('branch')->where('patient_id', $this->patient->id);
    }

    private function durationLabel($value, ?string $unit): ?string
    {
        if ($unit === 'until_finished') return 'until finished';

        return $value ? $value . ' ' . ($unit ?: 'days') : null;
    }

    /** "Add again": puts an earlier medication back on this prescription, with its eye, frequency and duration when it was prescribed here. */
    public function repeatMedication(string $source, int $id): void
    {
        $entry = $this->previousMedications->firstWhere('key', match ($source) { 'cart' => 'cart-', 'outside' => 'outside-', default => 'legacy-' } . $id);
        if ($entry && $source === 'outside') {
            $this->repeatOutsideDrug($entry, $id);
            return;
        }
        if (!$entry || !$entry['product_id']) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'That medication is not in your product list. Search for an alternative.']);
            return;
        }

        $count = count($this->productsList);
        $this->selectProduct($entry['product_id']);
        // Stopped by a patient alert: the warning is showing, nothing was added.
        if ($this->alertWarning) return;
        if ($source !== 'cart' || count($this->productsList) === $count) return;

        $cart = $this->patientCarts()->find($id);
        $index = array_key_last($this->productsList);
        if ($cart && ($this->productsList[$index]['is_drug'] ?? false)) {
            $this->productsList[$index]['eye'] = $this->lineEye(['eye' => $cart->eye, 'dosage_form' => $this->productsList[$index]['dosage_form'] ?? null]);
            $this->productsList[$index]['frequency'] = $cart->frequency;
            $this->productsList[$index]['duration_value'] = $cart->duration_value;
            $this->productsList[$index]['duration_unit'] = $cart->duration_unit ?: 'days';
            $this->productsList[$index]['instructions'] = $cart->instructions;
            $this->productsList[$index]['taper'] = (bool) $cart->taper;
            if ($cart->dose !== null) $this->productsList[$index]['dose'] = (float) $cart->dose;
            $this->productsList[$index]['meal_timing'] = $cart->meal_timing;
            $this->recalculateStrips($index, false);
        }
        $this->dispatch('notify', ...['type' => 'success', 'message' => $entry['item'] . ' added. Check the details before saving.']);
    }

    /** "Add again" for a drug bought outside: dispensed here when it is now in stock, else on the list to buy outside again. */
    private function repeatOutsideDrug(array $entry, int $id): void
    {
        $rx = \App\Models\OutsidePrescription::withoutGlobalScope('branch')->where('patient_id', $this->patient->id)->find($id);
        if (!$rx) return;
        $dosing = ['eye' => $rx->eye, 'frequency' => $rx->frequency, 'duration_value' => $rx->duration_value, 'duration_unit' => $rx->duration_unit ?: 'days',
            'instructions' => $rx->instructions, 'taper' => (bool) $rx->taper, 'dose' => $rx->dose !== null ? (float) $rx->dose : null, 'meal_timing' => $rx->meal_timing];

        $product = $rx->product_id ? Product::with('category')->find($rx->product_id) : null;
        if ($product && $product->canSupply() && $product->inActiveCategory()) {
            $count = count($this->productsList);
            $this->selectProduct($product->id);
            if (count($this->productsList) > $count) {
                $index = array_key_last($this->productsList);
                if ($this->productsList[$index]['is_drug'] ?? false) {
                    $this->productsList[$index] = array_merge($this->productsList[$index], $dosing);
                    $this->productsList[$index]['eye'] = $this->lineEye($this->productsList[$index]);
                    $this->recalculateStrips($index, false);
                }
                $this->dispatch('notify', ...['type' => 'success', 'message' => $rx->name . ' is in stock now, so it was added to dispense here. Check the details before saving.']);
            }
            return;
        }

        $count = count($this->outsideDrugs);
        $this->productSearch = $rx->name;
        $this->addOutsideDrug($product?->id);
        if (count($this->outsideDrugs) > $count) {
            $index = array_key_last($this->outsideDrugs);
            $this->outsideDrugs[$index] = array_merge($this->outsideDrugs[$index], $dosing, $rx->dosage_form ? ['dosage_form' => $rx->dosage_form] : []);
            $this->dispatch('notify', ...['type' => 'success', 'message' => $entry['item'] . ' added to buy outside. Check the details before saving.']);
        }
    }

    public function clearProductSelection()
    {
        $this->selectedProductId = null;
        $this->selectedProduct = null;
        $this->productPrice = null;
        $this->productSearch = '';
        $this->searchResults = [];
    }

    // ===================================
    // EYE & FREQUENCY EDITING (IN TABLE)
    // ===================================

    public function updateEye($index, $value)
    {
        if (!isset($this->productsList[$index])) return;

        if ($this->isLockedPrescriptionItem($this->productsList[$index])) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'This item has already been sold or dispensed.']);
            return;
        }

        if (!$this->isDrugPrescriptionItem($this->productsList[$index])) {
            $this->productsList[$index]['eye'] = null;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Eye selection is only required for drug prescriptions.']);
            return;
        }

        try {
            $this->productsList[$index]['eye'] = $value;

            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Eye updated!']);

        } catch (\Exception $e) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Invalid selection.']);
        }
    }

    public function editFrequency($index)
    {
        if (isset($this->productsList[$index])) {
            if ($this->isLockedPrescriptionItem($this->productsList[$index])) {
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'Cannot edit sold or dispensed items']);
                return;
            }

            if (!$this->isDrugPrescriptionItem($this->productsList[$index])) {
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'Eye and frequency are only required for drug prescriptions.']);
                return;
            }
            
            $this->editingFrequencyIndex = $index;
        }
    }

    public function updateFrequency($index, $value)
    {
        if (!isset($this->productsList[$index])) return;

        if ($this->isLockedPrescriptionItem($this->productsList[$index])) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'This item has already been sold or dispensed.']);
            return;
        }

        if (!$this->isDrugPrescriptionItem($this->productsList[$index])) {
            $this->productsList[$index]['frequency'] = null;
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Frequency is only required for drug prescriptions.']);
            return;
        }

        try {
            $this->productsList[$index]['frequency'] = $value;
            $this->editingFrequencyIndex = null;
            $this->recalculateStrips($index);

            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Frequency updated!']);

        } catch (\Exception $e) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Invalid selection.']);
        }
    }

    public function cancelFrequencyEdit()
    {
        $this->editingFrequencyIndex = null;
    }

    public function getClinicalTrendDataProperty(): array
    {
        $records = Consultations::chart($this->clearance->patient_id)
            ->where(function ($query) {
                $query->whereNotNull('IOPOD')
                    ->orWhereNotNull('IOPOS')
                    ->orWhereNotNull('vaOD6m')
                    ->orWhereNotNull('vaOS6m');
            })
            ->orderBy('created_at')
            ->get(['created_at', 'IOPOD', 'IOPOS', 'vaOD6m', 'vaOS6m']);

        $latest = $records->last();
        $hasVaData = $records->contains(fn ($record) =>
            $this->visualAcuityDecimal($record->vaOD6m) !== null
            || $this->visualAcuityDecimal($record->vaOS6m) !== null
        );
        $hasIopData = $records->contains(fn ($record) =>
            !is_null($record->IOPOD) || !is_null($record->IOPOS)
        );

        return [
            'labels' => $records->map(fn ($record) => $record->created_at->format('d M y'))->toArray(),
            'iop' => [
                'od' => $records->map(fn ($record) => is_null($record->IOPOD) ? null : (float) $record->IOPOD)->toArray(),
                'os' => $records->map(fn ($record) => is_null($record->IOPOS) ? null : (float) $record->IOPOS)->toArray(),
            ],
            'va' => [
                'od' => $records->map(fn ($record) => $this->visualAcuityDecimal($record->vaOD6m))->toArray(),
                'os' => $records->map(fn ($record) => $this->visualAcuityDecimal($record->vaOS6m))->toArray(),
                'odRaw' => $records->map(fn ($record) => $record->vaOD6m ?: null)->toArray(),
                'osRaw' => $records->map(fn ($record) => $record->vaOS6m ?: null)->toArray(),
            ],
            'summary' => [
                'visits' => $records->count(),
                'latestDate' => $latest ? $latest->created_at->format('d M, Y') : null,
                'latestIopOd' => $latest && !is_null($latest->IOPOD) ? (float) $latest->IOPOD : null,
                'latestIopOs' => $latest && !is_null($latest->IOPOS) ? (float) $latest->IOPOS : null,
                'latestVaOd' => $latest ? ($latest->vaOD6m ?: null) : null,
                'latestVaOs' => $latest ? ($latest->vaOS6m ?: null) : null,
                'hasVaData' => $hasVaData,
                'hasIopData' => $hasIopData,
                'highIopCount' => $records->filter(fn ($record) =>
                    ((float) $record->IOPOD > 21) || ((float) $record->IOPOS > 21)
                )->count(),
            ],
        ];
    }

    // Returns the VA lookup table for the given notation.
    // '6m'  → 6-metre Snellen (6/6, 6/12 …) + qualitative values
    // '20ft' → 20-foot Snellen (20/20, 20/40 …) + qualitative values
    // 'both' → all entries combined (used internally for converting stored values)
    public static function vaLogMarTable(string $notation = '6m'): array
    {
        $sixMetre = [
            '6/3'   => -0.30, '6/4'   => -0.18, '6/5'   => -0.08,
            '6/6'   =>  0.00, '6/7.5' =>  0.10, '6/9'   =>  0.18,
            '6/12'  =>  0.30, '6/15'  =>  0.40, '6/18'  =>  0.48,
            '6/24'  =>  0.60, '6/30'  =>  0.70, '6/36'  =>  0.78,
            '6/48'  =>  0.90, '6/60'  =>  1.00,
        ];
        $twentyFoot = [
            '20/10'  => -0.30, '20/13'  => -0.18, '20/16'  => -0.08,
            '20/20'  =>  0.00, '20/25'  =>  0.10, '20/30'  =>  0.18,
            '20/40'  =>  0.30, '20/50'  =>  0.40, '20/60'  =>  0.48,
            '20/80'  =>  0.60, '20/100' =>  0.70, '20/120' =>  0.78,
            '20/160' =>  0.90, '20/200' =>  1.00,
        ];
        $qualitative = [
            'CF'  =>  1.70,
            'HM'  =>  2.30,
            'LP'  =>  2.70,
            'NLP' =>  null,
        ];

        return match ($notation) {
            '20ft'  => $twentyFoot + $qualitative,
            'both'  => $sixMetre + $twentyFoot + $qualitative,
            default => $sixMetre + $qualitative,
        };
    }

    public static function nearVisualAcuityOptions(): array
    {
        return ['N4', 'N5', 'N6', 'N8', 'N10', 'N12', 'N14', 'N18', 'N24', 'N36', 'N48', 'N60'];
    }

    public function loadMoreAuditTrail(): void
    {
        $this->auditLimit = 25;
    }

    public static function lensPowerOptions(float $minimum = -20, float $maximum = 20): array
    {
        $options = [];
        for ($value = (int) round($minimum * 4); $value <= (int) round($maximum * 4); $value++) {
            $decimal = $value / 4;
            $key = number_format($decimal, 2, '.', '');
            $options[$key] = $decimal == 0.0 ? 'Plano (0.00)' : sprintf('%+.2f D', $decimal);
        }

        return $options;
    }

    public static function addPowerOptions(): array
    {
        return self::lensPowerOptions(0.50, 4.00);
    }

    public static function axisOptions(): array
    {
        $options = [];
        for ($axis = 1; $axis <= 180; $axis++) {
            $options[$axis] = str_pad((string) $axis, 3, '0', STR_PAD_LEFT) . '°';
        }

        return $options;
    }

    public function getRefractionPreviewProperty(): array
    {
        return [
            'od' => Refractions::formatPrescription($this->state['subjective_od_sphere'] ?? null, $this->state['subjective_od_cylinder'] ?? null, $this->state['subjective_od_axis'] ?? null),
            'os' => Refractions::formatPrescription($this->state['subjective_os_sphere'] ?? null, $this->state['subjective_os_cylinder'] ?? null, $this->state['subjective_os_axis'] ?? null),
            'od_add' => Refractions::formatPower($this->state['subjective_od_add'] ?? null),
            'os_add' => Refractions::formatPower($this->state['subjective_os_add'] ?? null),
        ];
    }

    public function getRefractionWarningsProperty(): array
    {
        $warnings = [];
        foreach (['od' => 'OD', 'os' => 'OS'] as $eye => $label) {
            $cylinder = $this->state["subjective_{$eye}_cylinder"] ?? null;
            $axis = $this->state["subjective_{$eye}_axis"] ?? null;
            if ($cylinder !== null && $cylinder !== '' && ($axis === null || $axis === '')) $warnings[] = "{$label}: cylinder requires an axis.";
            if (($cylinder === null || $cylinder === '') && $axis !== null && $axis !== '') $warnings[] = "{$label}: axis is present without cylinder power.";

            $objective = $this->state["objective_{$eye}_sphere"] ?? null;
            $subjective = $this->state["subjective_{$eye}_sphere"] ?? null;
            if (is_numeric($objective) && is_numeric($subjective) && abs((float) $objective - (float) $subjective) >= 2) {
                $warnings[] = "{$label}: objective and subjective sphere differ by 2.00 D or more.";
            }
        }

        $odAdd = $this->state['subjective_od_add'] ?? null;
        $osAdd = $this->state['subjective_os_add'] ?? null;
        if (($odAdd === null || $odAdd === '') xor ($osAdd === null || $osAdd === '')) $warnings[] = 'ADD has been entered for only one eye.';

        $pd = $this->state['pd'] ?? null;
        if (is_numeric($pd) && ((float) $pd < 40 || (float) $pd > 80)) $warnings[] = 'PD is outside the usual 40–80 mm range; please verify it.';

        return $warnings;
    }

    public function getRefractionCompletenessProperty(): array
    {
        $objective = collect(['objective_od_sphere', 'objective_os_sphere'])
            ->every(fn ($key) => array_key_exists($key, $this->state) && $this->state[$key] !== '' && $this->state[$key] !== null);
        $subjective = collect(['subjective_od_sphere', 'subjective_od_bcva', 'subjective_os_sphere', 'subjective_os_bcva'])
            ->every(fn ($key) => array_key_exists($key, $this->state) && $this->state[$key] !== '' && $this->state[$key] !== null);
        $dispensing = !($this->state['dispensing_required'] ?? false)
            || (filled($this->state['pd'] ?? null) && filled($this->state['lensType'] ?? null));

        return compact('objective', 'subjective', 'dispensing');
    }

    public function getPreviousRefractionProperty(): ?Refractions
    {
        if (!$this->patient?->id) return null;

        return Refractions::chart($this->patient->id)->with(['consultation', 'user'])
            ->when($this->consultationID, fn ($query) => $query->where('consultation_id', '!=', $this->consultationID))
            ->latest('created_at')
            ->first();
    }

    public function copyPreviousRefraction(): void
    {
        $previous = $this->getPreviousRefractionProperty();
        if (!$previous || !$previous->hasStructuredSubjective()) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'The previous refraction uses the legacy format and cannot be copied safely.']);
            return;
        }

        foreach (['od', 'os'] as $eye) {
            foreach (['sphere', 'cylinder', 'axis', 'add', 'bcva'] as $measurement) {
                $this->state["subjective_{$eye}_{$measurement}"] = $previous->{"subjective_{$eye}_{$measurement}"};
            }
            $this->state['refraction' . strtoupper($eye) . '_near_va'] = $previous->{'refraction' . strtoupper($eye) . '_near_va'};
        }
        $this->state['pd'] = $previous->pd;
        $this->refractionSection = 'subjective';
        $this->dispatch('notify', ...['type' => 'info', 'message' => 'Previous values copied as an unverified starting point. Review before saving.']);
    }

    public function copyObjectiveToSubjective(): void
    {
        foreach (['od', 'os'] as $eye) {
            foreach (['sphere', 'cylinder', 'axis'] as $measurement) {
                $this->state["subjective_{$eye}_{$measurement}"] = $this->state["objective_{$eye}_{$measurement}"] ?? null;
            }
            if (filled($this->state["objective_{$eye}_va"] ?? null)) {
                $this->state["subjective_{$eye}_bcva"] = $this->state["objective_{$eye}_va"];
            }
        }
        $this->refractionSection = 'subjective';
    }

    /** The small copy icon on the OD row: the right eye's findings into the left eye, for one table. */
    public function copyRightEyeToLeft(string $section): void
    {
        $fields = $section === 'objective'
            ? ['objective_%s_sphere', 'objective_%s_cylinder', 'objective_%s_axis', 'objective_%s_va']
            : ['subjective_%s_sphere', 'subjective_%s_cylinder', 'subjective_%s_axis', 'subjective_%s_add', 'subjective_%s_bcva'];

        foreach ($fields as $field) {
            $this->state[sprintf($field, 'os')] = $this->state[sprintf($field, 'od')] ?? null;
        }
        if ($section !== 'objective') {
            $this->state['refractionOS_near_va'] = $this->state['refractionOD_near_va'] ?? null;
        }
        $this->refractionSection = $section === 'objective' ? 'objective' : 'subjective';
    }

    public function copyOdAddToOs(): void
    {
        $this->state['subjective_os_add'] = $this->state['subjective_od_add'] ?? null;
    }

    public function copyOdNearVaToOs(): void
    {
        $this->state['refractionOS_near_va'] = $this->state['refractionOD_near_va'] ?? null;
    }

    /** "ADD for age" chips on the redesigned Refraction worksheet: the same near addition for both eyes. */
    public function setAddBoth(string $value): void
    {
        if (! is_numeric($value) || (float) $value < 0.25 || (float) $value > 4) {
            return;
        }
        $add = sprintf('%.2f', (float) $value);
        $this->state['subjective_od_add'] = $add;
        $this->state['subjective_os_add'] = $add;
    }

    public function applyRefractionPreset(string $preset): void
    {
        if ($preset === 'plano') {
            foreach (['od', 'os'] as $eye) $this->state["subjective_{$eye}_sphere"] = '0.00';
        } elseif ($preset === 'no_cylinder') {
            foreach (['od', 'os'] as $eye) {
                $this->state["subjective_{$eye}_cylinder"] = null;
                $this->state["subjective_{$eye}_axis"] = null;
            }
        } elseif ($preset === 'no_add') {
            $this->state['subjective_od_add'] = null;
            $this->state['subjective_os_add'] = null;
        } elseif ($preset === 'equal_add') {
            $this->copyOdAddToOs();
        }
    }

    private function availableReminderChannels(): array
    {
        $channels = ['none'];
        if ($this->smsReminderAvailable) $channels[] = 'sms';
        if ($this->whatsAppReminderAvailable) $channels[] = 'whatsapp';
        if ($this->smsReminderAvailable && $this->whatsAppReminderAvailable) $channels[] = 'both';

        return $channels;
    }

    private function defaultReminderChannel(): string
    {
        return $this->whatsAppReminderAvailable ? 'whatsapp' : ($this->smsReminderAvailable ? 'sms' : 'none');
    }

    private function doctorHasAppointmentConflict(string $scheduledAt, ?int $exceptAppointmentId = null): bool
    {
        $scheduled = Carbon::parse($scheduledAt);

        return Appointments::query()
            ->where('doctor_id', Auth::id())
            ->whereNotIn('status', ['Cancelled', 'Canceled', 'Missed', 'Done'])
            ->when($exceptAppointmentId, fn ($query) => $query->where('id', '!=', $exceptAppointmentId))
            ->whereBetween('scheduled_at', [$scheduled->copy()->subMinutes(29), $scheduled->copy()->addMinutes(29)])
            ->exists();
    }

    public function resetRefractionChanges(): void
    {
        if ($this->consultationID) $this->loadRefractionData($this->consultationID);
        $this->dispatch('refraction-form-clean');
    }

    public function updatedState($value, string $key): void
    {
        if (preg_match('/^(objective|subjective)_(od|os)_(sphere|cylinder|add)$/', $key)) {
            $this->state[$key] = $value = self::signedPower($value);
        }
        if (preg_match('/^(objective|subjective)_(od|os)_cylinder$/', $key, $matches)
            && ($value === null || $value === '' || (float) $value === 0.0)) {
            $this->state[$matches[1] . '_' . $matches[2] . '_axis'] = null;
        }
    }

    /**
     * A lens power as the clinician reads it: "+0.50", "-1.25", "0.00" (9 Dec 2026). The boxes are text, so the
     * sign shows and the OD → OS copy carries it. Anything that is not a number is left as typed for validation.
     */
    public static function signedPower($value): ?string
    {
        $value = is_string($value) ? str_replace([' ', ','], ['', '.'], trim($value)) : $value;
        if ($value === null || $value === '') return null;
        if (! is_numeric($value)) return (string) $value;
        $number = round((float) $value, 2);

        return $number == 0.0 ? '0.00' : sprintf('%+.2f', $number);
    }

    /** Saved or copied powers ("0.5", "-1.250") shown the same way as typed ones. */
    private function signRefractionPowers(): void
    {
        foreach (['objective', 'subjective'] as $section) {
            foreach (['od', 'os'] as $eye) {
                foreach (['sphere', 'cylinder', 'add'] as $measure) {
                    $key = "{$section}_{$eye}_{$measure}";
                    if (array_key_exists($key, $this->state)) $this->state[$key] = self::signedPower($this->state[$key]);
                }
            }
        }
    }

    private function visualAcuityDecimal($value): ?float
    {
        $value = trim((string) $value);
        if ($value === '') return null;

        $table = self::vaLogMarTable('both');

        // Exact lookup (case-insensitive)
        foreach ($table as $label => $logmar) {
            if (strcasecmp($value, $label) === 0) return $logmar;
        }

        // Already a bare LogMAR number (e.g. "0.30", "-0.18")
        if (is_numeric($value)) return (float) $value;

        // Unlisted Snellen fraction: compute LogMAR = log10(denominator/numerator)
        if (preg_match('/(\d+(?:\.\d+)?)\s*\/\s*(\d+(?:\.\d+)?)/', $value, $m)) {
            $num = (float) $m[1];
            $den = (float) $m[2];
            return ($num > 0 && $den > 0) ? round(log10($den / $num), 2) : null;
        }

        return null;
    }

    public function getEyeDiseaseRiskFlagsProperty(): array
    {
        $records = Consultations::chart($this->clearance->patient_id)->with('diagnoses')
            ->latest()
            ->limit(12)
            ->get();

        $latest = $records->first();
        $allText = $this->clinicalTextForRisk($records);
        $diagnosisText = $records->flatMap(fn ($record) => $record->diagnoses->pluck('name'))->implode(' ');
        $latestIopOd = $latest && !is_null($latest->IOPOD) ? (float) $latest->IOPOD : null;
        $latestIopOs = $latest && !is_null($latest->IOPOS) ? (float) $latest->IOPOS : null;
        $latestCdrOd = $this->extractFirstNumber($latest->cdrOD ?? null);
        $latestCdrOs = $this->extractFirstNumber($latest->cdrOS ?? null);
        $highIopCount = $records->filter(fn ($record) =>
            ((float) $record->IOPOD > 21) || ((float) $record->IOPOS > 21)
        )->count();

        return [
            [
                'name' => 'Glaucoma',
                'level' => $this->containsAny($diagnosisText, ['glaucoma'])
                    || $highIopCount > 0
                    || max($latestCdrOd ?? 0, $latestCdrOs ?? 0) >= 0.6
                    || (is_numeric($latestCdrOd) && is_numeric($latestCdrOs) && abs($latestCdrOd - $latestCdrOs) >= 0.2)
                    ? 'warning' : 'low',
                'reasons' => array_values(array_filter([
                    $this->containsAny($diagnosisText, ['glaucoma']) ? 'Glaucoma diagnosis recorded' : null,
                    $highIopCount > 0 ? "{$highIopCount} visit(s) with IOP above 21 mmHg" : null,
                    max($latestCdrOd ?? 0, $latestCdrOs ?? 0) >= 0.6 ? 'Large CDR recorded' : null,
                    (is_numeric($latestCdrOd) && is_numeric($latestCdrOs) && abs($latestCdrOd - $latestCdrOs) >= 0.2) ? 'CDR asymmetry recorded' : null,
                ])),
            ],
            [
                'name' => 'Cataract',
                'level' => $this->containsAny($allText, ['cataract', 'lens opacity', 'nuclear sclerosis', 'cortical opacity', 'posterior subcapsular', 'psc'])
                    ? 'warning' : 'low',
                'reasons' => $this->containsAny($allText, ['cataract', 'lens opacity', 'nuclear sclerosis', 'cortical opacity', 'posterior subcapsular', 'psc'])
                    ? ['Cataract or lens opacity terms found in clinical records']
                    : [],
            ],
            [
                'name' => 'Diabetic Eye Disease',
                'level' => $this->containsAny($allText, ['diabetic', 'diabetes', 'retinopathy', 'npdr', 'pdr', 'macular edema', 'macular oedema', 'dme'])
                    ? 'warning' : 'low',
                'reasons' => $this->containsAny($allText, ['diabetic', 'diabetes', 'retinopathy', 'npdr', 'pdr', 'macular edema', 'macular oedema', 'dme'])
                    ? ['Diabetes or retinopathy terms found in clinical records']
                    : [],
            ],
        ];
    }

    public function getUrgentReferralReasonsProperty(): array
    {
        $text = strtolower(implode(' ', array_filter([
            $this->state['chiefComplaint'] ?? '',
            $this->state['others'] ?? '',
            $this->state['notes'] ?? '',
            implode(' ', $this->normalizeOdq($this->state['odq'] ?? [])),
        ])));

        $rules = [
            'Sudden vision loss' => ['sudden vision loss', 'sudden loss of vision', 'acute vision loss', 'vision loss', 'loss of vision'],
            'Ocular trauma' => ['trauma', 'injury', 'hit eye', 'foreign body', 'chemical injury', 'chemical burn'],
            'Severe eye pain' => ['severe pain', 'severe eye pain', 'painful red eye'],
            'Flashes or floaters' => ['flashes', 'floaters', 'flashes and floaters'],
        ];

        $reasons = [];
        foreach ($rules as $label => $needles) {
            if ($this->containsAny($text, $needles)) {
                $reasons[] = $label;
            }
        }

        $odqDetails = is_array($this->state['odq_details'] ?? null) ? $this->state['odq_details'] : [];
        $hasSevereGradedPain = collect($odqDetails)->contains(function ($detail) {
            if (!is_array($detail) || ($detail['severity'] ?? null) !== '+++') {
                return false;
            }

            return in_array(mb_strtolower(trim((string) ($detail['symptom'] ?? ''))), [
                'pain', 'eye pain', 'severe eye pain',
            ], true);
        });
        if ($hasSevereGradedPain) {
            $reasons[] = 'Severe eye pain (+++)';
        }

        $iopOd = $this->state['IOPOD'] ?? null;
        $iopOs = $this->state['IOPOS'] ?? null;
        if ((is_numeric($iopOd) && (float) $iopOd >= 35) || (is_numeric($iopOs) && (float) $iopOs >= 35)) {
            $reasons[] = 'Very high IOP';
        }

        return array_values(array_unique($reasons));
    }

    public function createUrgentReferralDraft()
    {
        if (!LicenseService::has(Feature::REFERRALS)) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'Referral letters are not included in your plan.']);
            return;
        }

        $reasons = $this->urgentReferralReasons;

        if (empty($reasons)) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'No urgent referral red flag is currently detected.']);
            return;
        }

        $diagnosis = collect($this->selectedDiagnoses)->pluck('name')->filter()->implode(', ');

        $referral = Referral::create([
            'letter_type' => 'referral',
            'referred_by' => Auth::id(),
            'patient_id' => $this->patient->id,
            'referral_to' => 'Ophthalmologist / Emergency Eye Unit',
            'referral_date' => now()->toDateString(),
            'patient_name' => $this->patient->name,
            'patient_age_sex' => trim(($this->patient->age ?? 'N/A') . ' / ' . ($this->patient->gender ?? 'N/A')),
            'patient_contact' => $this->patient->contact,
            'complaint' => $this->state['chiefComplaint'] ?? null,
            'va_od' => $this->state['vaOD6m'] ?? null,
            'va_os' => $this->state['vaOS6m'] ?? null,
            // Each finding says which eye and what it is, so the receiving doctor can read it.
            'anterior_segment' => $this->labelledFindings(['Cornea OD' => 'corneaOD', 'Cornea OS' => 'corneaOS', 'Lens OD' => 'lensOD', 'Lens OS' => 'lensOS']),
            'posterior_segment' => $this->labelledFindings(['Fundus OD' => 'fundusOD', 'Fundus OS' => 'fundusOS', 'C/D OD' => 'cdrOD', 'C/D OS' => 'cdrOS']),
            'iop' => trim('OD: ' . ($this->state['IOPOD'] ?? 'N/A') . ', OS: ' . ($this->state['IOPOS'] ?? 'N/A')),
            'diagnosis' => $diagnosis ?: null,
            'reason_for_referral' => 'URGENT: ' . implode(', ', $reasons),
            'management' => $this->state['notes'] ?? null,
            'status' => 'pending',
        ]);

        AuditTrail::record(
            'referral.urgent_draft_created',
            'Created urgent referral draft #' . $referral->id,
            $referral,
            [],
            ['reasons' => $reasons],
            $this->patient->id
        );

        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Urgent referral draft created. Open Referrals to complete or print it.']);
    }

    /** "Cornea OD: clear | Lens OS: cataract" from the consultation fields that were filled in. */
    private function labelledFindings(array $fields): string
    {
        return collect($fields)
            ->map(fn ($key, $label) => filled($this->state[$key] ?? null) ? "{$label}: {$this->state[$key]}" : null)
            ->filter()->implode(' | ');
    }

    private function clinicalTextForRisk($records): string
    {
        return strtolower($records->map(function ($record) {
            return implode(' ', array_filter([
                $record->chiefComplaint,
                $record->others,
                implode(' ', $record->odq ?? []),
                $record->lensOD,
                $record->lensOS,
                $record->fundusOD,
                $record->fundusOS,
                $record->cdrOD,
                $record->cdrOS,
                $record->notes,
                $record->diagnoses->pluck('name')->implode(' '),
            ]));
        })->implode(' '));
    }

    private function containsAny(string $haystack, array $needles): bool
    {
        return Str::contains(strtolower($haystack), array_map('strtolower', $needles));
    }

    private function extractFirstNumber($value): ?float
    {
        if (preg_match('/\d+(?:\.\d+)?/', (string) $value, $matches)) {
            return (float) $matches[0];
        }

        return null;
    }

    // ===================================
    // PRESCRIPTION MANAGEMENT
    // ===================================

    public function removeProduct($index)
    {
        if (isset($this->productsList[$index])) {
            if ($this->isLockedPrescriptionItem($this->productsList[$index])) {
                $this->dispatch('notify', ...['type' => 'error', 'message' => self::canChangeLine($this->productsList[$index]['added_by'] ?? null)
                    ? 'Cannot remove sold or dispensed items' : 'Only the doctor who prescribed this item can remove it.']);
                return;
            }
            
            unset($this->productsList[$index]);
            $this->productsList = array_values($this->productsList);
        }
    }

    /** A line is never saved at 0 or blank: it would go through the till and print as 0 on the receipt. */
    private function normalizeProductQuantities(): void
    {
        foreach ($this->productsList as $index => $item) {
            if ((int) ($item['quantity'] ?? 0) < 1 && ! $this->isLockedPrescriptionItem($item)) {
                $this->productsList[$index]['quantity'] = 1;
                $this->productsList[$index]['total'] = (float) ($item['price'] ?? 0);
            }
        }
    }

    public function updateProductQuantity($index, $newQuantity)
    {
        if (!isset($this->productsList[$index])) {
            return;
        }

        if ($this->isLockedPrescriptionItem($this->productsList[$index])) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Cannot edit sold or dispensed items']);
            return;
        }

        $newQuantity = max(1, (int) $newQuantity);

        $availableQuantity = $this->availableQuantityForPrescriptionItem($this->productsList[$index]);

        if ($newQuantity > $availableQuantity) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => "Only {$availableQuantity} units available in stock"]);
            // The box already holds what was typed (0, blank, too many): put back a quantity that can be sold.
            $newQuantity = max(1, min($availableQuantity, (int) ($this->productsList[$index]['total'] / max(0.01, (float) $this->productsList[$index]['price']))));
        }

        $this->productsList[$index]['quantity'] = $newQuantity;
        $this->productsList[$index]['total'] = $newQuantity * $this->productsList[$index]['price'];
        $this->productsList[$index]['qty_manual'] = true;
    }

    public function clearPrescription()
    {
        // Lines that are sold or dispensed stay.
        $this->productsList = array_values(
            array_filter($this->productsList, fn($item) => $this->isLockedPrescriptionItem($item))
        );
        $this->outsideDrugs = [];

        $this->resetProductForm();
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Prescription cleared (dispensed items kept)']);
    }

    public function savePrescription()
    {
        $this->normalizeProductQuantities();
        if (!$this->consultationID) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Please create or select a consultation first before saving prescription']);
            return;
        }

        if (empty($this->productsList) && empty($this->outsideDrugs)) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Please add at least one product to the prescription']);
            return;
        }

        if (!$this->validatePrescriptionItems()) {
            return;
        }

        DB::beginTransaction();
        try {
            $consultation = Consultations::where('patient_id', $this->patient->id)->findOrFail($this->consultationID);
            $this->syncOutsideDrugs($consultation);

            // Only outside drugs on screen: leave the consultation's cart items as they are.
            if (empty($this->productsList)) {
                DB::commit();
                $this->loadOutsideDrugs();
                $this->dispatch('notify', ...['type' => 'success', 'message' => 'Prescription saved. Print the slip for the drugs to buy outside.']);
                return;
            }

            $existingCartIds = Cart::where('consultation_id', $this->consultationID)->pluck('id')->toArray();
            $updatedCartIds = [];

            foreach ($this->productsList as $index => $productItem) {
                $isDrug = $this->isDrugPrescriptionItem($productItem);

                if (isset($productItem['cart_id'])) {
                    $cartItem = Cart::where('consultation_id', $consultation->id)
                        ->where('patient_id', $this->patient->id)
                        ->find($productItem['cart_id']);
                    if ($cartItem && !$cartItem->is_dispensed && !$cartItem->purchased && self::canChangeLine($cartItem->dispensed_by)) {
                        $cartItem->update([
                            'quantity' => $productItem['quantity'],
                            'price' => $productItem['price'],
                            'total' => $productItem['total'],
                            'eye' => $isDrug ? $this->lineEye($productItem) : null,
                            'frequency' => $isDrug ? ($productItem['frequency'] ?? null) : null,
                            'duration_value' => $isDrug ? ($productItem['duration_value'] ?? null) : null,
                            'duration_unit' => $isDrug ? ($productItem['duration_unit'] ?? null) : null,
                            'instructions' => $isDrug ? DrugInstructions::clean($productItem['instructions'] ?? null) : null,
                            'taper' => $isDrug && ($productItem['taper'] ?? false),
                            'dosage_form' => $isDrug ? $this->formFields($productItem)['dosage_form'] : null,
                            'dose' => $isDrug ? $this->formFields($productItem)['dose'] : null,
                            'meal_timing' => $isDrug ? $this->formFields($productItem)['meal_timing'] : null,
                        ]);
                        $updatedCartIds[] = $cartItem->id;
                    } elseif ($cartItem && ($cartItem->is_dispensed || $cartItem->purchased || ! self::canChangeLine($cartItem->dispensed_by))) {
                        $updatedCartIds[] = $cartItem->id;
                    }
                } else {
                    $newCartItem = Cart::create([
                        'patient_id' => $this->clearance->patient_id,
                        'dispensed_by' => Auth::id(),
                        'consultation_id' => $this->consultationID,
                        'product_id' => $productItem['product_id'],
                        'quantity' => $productItem['quantity'],
                        'price' => $productItem['price'],
                        'total' => $productItem['total'],
                        'eye' => $isDrug ? $this->lineEye($productItem) : null,
                        'frequency' => $isDrug ? ($productItem['frequency'] ?? null) : null,
                        'duration_value' => $isDrug ? ($productItem['duration_value'] ?? null) : null,
                        'duration_unit' => $isDrug ? ($productItem['duration_unit'] ?? null) : null,
                        'instructions' => $isDrug ? DrugInstructions::clean($productItem['instructions'] ?? null) : null,
                        'taper' => $isDrug && ($productItem['taper'] ?? false),
                        'dosage_form' => $isDrug ? $this->formFields($productItem)['dosage_form'] : null,
                        'dose' => $isDrug ? $this->formFields($productItem)['dose'] : null,
                        'meal_timing' => $isDrug ? $this->formFields($productItem)['meal_timing'] : null,
                        'status' => 'pending',
                        'is_dispensed' => false,
                        'purchased' => false,
                    ]);
                    
                    $this->productsList[$index]['cart_id'] = $newCartItem->id;
                    $updatedCartIds[] = $newCartItem->id;
                }
            }

            $cartItemsToDelete = array_intersect(array_diff($existingCartIds, $updatedCartIds), $this->loadedCartIds);
            Cart::whereIn('id', $cartItemsToDelete)
                ->where('is_dispensed', false)
                ->where('purchased', false)
                ->get(['id'])
                ->each->delete();

            $consultation->update([
                'prescribed_products' => $this->productsList,
            ]);

            AuditTrail::record(
                'prescription.updated',
                'Updated prescription for Consultation #' . $consultation->id,
                $consultation,
                [],
                ['items' => count($this->productsList), 'outside_items' => count($this->outsideDrugs), 'total' => $this->calculateTotal()],
                $this->patient->id
            );

            DB::commit();

            $this->reloadProductsListFromDatabase();
            $outsideCount = count($this->outsideDrugs);

            $dispensedCount = collect($this->productsList)->where('is_dispensed', true)->count();
            $msg = $dispensedCount > 0
                ? 'Prescription saved. ' . $dispensedCount . ' item(s) already dispensed by pharmacy.'
                : 'Prescription saved successfully to Consultation #' . $this->consultationID;
            if ($outsideCount > 0) $msg .= ' ' . $outsideCount . ' to buy outside: print the slip.';
            $this->dispatch('notify', ...['type' => 'success', 'message' => $msg]);

            $this->resetProductForm();
            // Stays on Management: follow-up, recall and the management note are on the same tab; Finish visit moves on.

        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to save prescription: ' . $e->getMessage()]);
        }
    }

    private function reloadProductsListFromDatabase()
    {
        if (!$this->consultationID) {
            return;
        }
        $this->loadOutsideDrugs();

        $consultation = Consultations::with('cartItems.product.category', 'user', 'patient')
            ->where('patient_id', $this->patient->id)
            ->find($this->consultationID);
        
        if ($consultation && $consultation->cartItems) {
            $cartItemIds = $consultation->cartItems->pluck('id')->toArray();
            $refundedCartIds = [];
            if (!empty($cartItemIds)) {
                $refundedCartIds = \App\Models\SaleItem::whereIn('cart_id', $cartItemIds)
                    ->whereHas('sale', fn($q) => $q->where('is_refunded', true))
                    ->pluck('cart_id')
                    ->flip()
                    ->toArray();
            }

            $this->loadedCartIds = $consultation->cartItems->pluck('id')->all();
            $this->productsList = $consultation->cartItems->map(function($cartItem) use ($refundedCartIds) {
                $isDrug = $this->isDrugProduct($cartItem->product);

                return [
                    'cart_id' => $cartItem->id,
                    'product_id' => $cartItem->product_id,
                    'name' => $cartItem->product->name,
                    'batch_number' => $cartItem->product->batch_number ?? null,
                    'category_name' => $cartItem->product->category->name ?? null,
                    'is_drug' => $isDrug,
                    'quantity' => $cartItem->quantity,
                    'price' => $cartItem->price,
                    'total' => ($cartItem->is_dispensed || $cartItem->purchased) ? 0 : $cartItem->total,
                    'eye' => $isDrug ? $this->lineEye(['eye' => $cartItem->eye, 'dosage_form' => $this->cartForm($cartItem)]) : null,
                    'frequency' => $isDrug ? $cartItem->frequency : null,
                    'duration_value' => $isDrug ? $cartItem->duration_value : null,
                    'duration_unit' => $isDrug ? $cartItem->duration_unit : null,
                    'instructions' => $isDrug ? $cartItem->instructions : null,
                    'taper' => $isDrug && $cartItem->taper,
                    'dosage_form' => $isDrug ? $this->cartForm($cartItem) : null,
                    'pack_size' => $isDrug ? $cartItem->product?->pack_size : null,
                    'dose' => $isDrug && $cartItem->dose !== null ? (float) $cartItem->dose : null,
                    'meal_timing' => $isDrug ? $cartItem->meal_timing : null,
                    'qty_manual' => true,
                    'is_dispensed' => $cartItem->is_dispensed,
                    'purchased' => $cartItem->purchased,
                    'added_by' => $cartItem->dispensed_by,
                    'others_line' => ! self::canChangeLine($cartItem->dispensed_by),
                    'dispensed_at' => $cartItem->dispensed_at,
                    'status' => $cartItem->status,
                    'is_refunded' => isset($refundedCartIds[$cartItem->id]),
                ];
            })->toArray();
        }
    }

    public function refreshPrescriptionStatus()
    {
        $this->reloadProductsListFromDatabase();
        
        $dispensedCount = collect($this->productsList)->where('is_dispensed', true)->count();
        $heldCount = collect($this->productsList)->where('purchased', true)->where('is_dispensed', false)->count();
        $pendingCount = collect($this->productsList)->where('is_dispensed', false)->where('purchased', false)->count();

        $this->dispatch('notify', ...['type' => 'success', 'message' => "Status refreshed: {$dispensedCount} dispensed, {$heldCount} on hold, {$pendingCount} pending"]);
    }

    public function calculateTotal()
    {
        // Still to pay: every line not yet sold or dispensed, another doctor's included.
        return collect($this->productsList)
            ->reject(fn ($item) => (bool) ($item['is_dispensed'] ?? false) || (bool) ($item['purchased'] ?? false))
            ->sum(fn ($item) => (float) ($item['total'] ?? 0));
    }

    // ===================================
    // CONSULTATION MANAGEMENT
    // ===================================

    public function fillNormalExamination(string $eye = 'both'): void
    {
        if ($this->getConsultationFieldsLockedProperty()) {
            return;
        }

        $suffixes = match ($eye) {
            'od' => ['OD'],
            'os' => ['OS'],
            default => ['OD', 'OS'],
        };

        foreach (self::NORMAL_EXAM_FINDINGS as $field => $normalFinding) {
            foreach ($suffixes as $suffix) {
                $key = $field . $suffix;

                if (trim((string) ($this->state[$key] ?? '')) === '') {
                    $this->state[$key] = $normalFinding;
                }
            }
        }
    }

    /**
     * The patient's visit before the one open here (any branch: the chart is shared), for
     * "Copy last visit" on the examination and diagnoses. A new visit uses the latest one.
     */
    public function getPreviousVisitProperty(): ?Consultations
    {
        if (! $this->patient?->id) {
            return null;
        }
        $openedAt = $this->isEditMode && $this->consultation ? $this->consultation->created_at : null;

        return Consultations::chart($this->patient->id)->with('diagnoses:id,name')
            ->when($this->consultationID, fn ($q) => $q->where('id', '!=', $this->consultationID))
            ->when($openedAt, fn ($q) => $q->where('created_at', '<', $openedAt))
            ->latest('created_at')->latest('id')->first();
    }

    /**
     * Copies the last visit's descriptive findings (lids to fundus, C/D ratio) into the fields still empty.
     * Visual acuity and eye pressure are measured again at every visit, so they are never copied.
     */
    public function copyPreviousExamination(): void
    {
        if ($this->getConsultationFieldsLockedProperty()) {
            return;
        }
        $previous = $this->previousVisit;
        if (! $previous) {
            $this->dispatch('notify', ...['type' => 'warning', 'message' => 'This patient has no earlier visit to copy from.']);
            return;
        }

        $copied = 0;
        $kept = 0;
        foreach ([...array_keys(self::NORMAL_EXAM_FINDINGS), 'cdr'] as $field) {
            foreach (['OD', 'OS'] as $suffix) {
                $key = $field.$suffix;
                $value = trim((string) ($previous->{$key} ?? ''));
                if ($value === '') {
                    continue;
                }
                if (trim((string) ($this->state[$key] ?? '')) !== '') {
                    $kept++;
                    continue;
                }
                $this->state[$key] = $value;
                $copied++;
            }
        }

        $from = $previous->created_at->format('j M Y');
        $this->dispatch('notify', ...$copied === 0
            ? ['type' => 'info', 'message' => $kept ? "Nothing copied: the findings from {$from} are already filled in here." : "The visit of {$from} has no examination findings to copy."]
            : ['type' => 'info', 'message' => "{$copied} findings copied from {$from}".($kept ? ", {$kept} you had filled in were kept" : '').'. Check each eye before saving. V/A and IOP are not copied.']);
    }

    /** The visit the Management tab works on. */
    private function managementVisit(): ?Consultations
    {
        return $this->consultationID
            ? Consultations::where('patient_id', $this->patient->id)->find($this->consultationID)
            : null;
    }

    private function loadManagementNote(): void
    {
        $this->managementNote = (string) ($this->managementVisit()?->management_note ?? '');
        $this->managementAddendum = '';
        $this->resetValidation(['managementNote', 'managementAddendum']);
    }

    /** Anyone may write the management note while the visit is open; like the consultation, it locks after 24 hours. */
    public function getManagementNoteLockedProperty(): bool
    {
        return (bool) $this->managementVisit()?->created_at?->lt(now()->subHours(self::EDIT_HOURS));
    }

    /** Signed additions to the management note after it locked, oldest first. */
    public function getManagementAddendaProperty(): \Illuminate\Support\Collection
    {
        if (! $this->consultationID) {
            return collect();
        }

        return ConsultationNote::withoutGlobalScope('branch')->with('user:id,name')
            ->where('consultation_id', $this->consultationID)->where('note_type', ConsultationNote::MANAGEMENT)
            ->oldest()->get();
    }

    /** After 24 hours the management note itself is kept as written; anyone adds a signed, dated addendum. */
    public function addManagementAddendum(): void
    {
        $visit = $this->managementVisit();
        if (! $visit || ! $this->managementNoteLocked) {
            return;
        }
        $this->validate(['managementAddendum' => 'required|string|min:2|max:2000'], [], ['managementAddendum' => 'addendum']);

        $note = ConsultationNote::create([
            'consultation_id' => $visit->id,
            'patient_id' => $visit->patient_id,
            'user_id' => Auth::id(),
            'note_type' => ConsultationNote::MANAGEMENT,
            'note' => trim((string) $this->managementAddendum),
        ]);
        AuditTrail::record('consultation.management_addendum', 'Added management addendum to consultation #'.$visit->id,
            $note, [], ['note' => $note->note], $this->patient->id);

        $this->managementAddendum = '';
        $this->resetValidation('managementAddendum');
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Management addendum added. It prints on the visit card.']);
    }

    public function saveManagementNote(): void
    {
        $visit = $this->managementVisit();
        if (! $visit) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Save the consultation first: the note belongs to a visit.']);
            return;
        }
        if ($this->managementNoteLocked) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'This visit was recorded more than 24 hours ago, so its management note can no longer be changed. Add an addendum below the note instead.']);
            return;
        }
        $this->validate(['managementNote' => 'nullable|string|max:2000']);

        $note = trim((string) $this->managementNote);
        $before = $visit->management_note;
        if ((string) $before === $note) {
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'No changes to save.']);
            return;
        }
        $visit->update(['management_note' => $note !== '' ? $note : null]);
        AuditTrail::record('consultation.management_note', 'Management note '.($before ? 'changed' : 'added').' on consultation #'.$visit->id,
            $visit, ['management_note' => $before], ['management_note' => $visit->management_note], $this->patient->id);
        $this->managementNote = (string) ($visit->management_note ?? '');
        $this->dispatch('notify', ...['type' => 'success', 'message' => 'Management note saved. It prints on the visit card.']);
    }

    /** End of the visit, from the Management tab: on to Clinical Documents (scans), or back to the summary without them. */
    public function finishVisit(): void
    {
        if (LicenseService::has(Feature::CLINICAL_DOCUMENTS)) {
            $this->documentConsultationId = (string) $this->consultationID;
            $this->switchTab('bills');
        } else {
            $this->switchTab('history');
        }
    }

    public function clearExaminationFindings(string $eye = 'both'): void
    {
        if ($this->getConsultationFieldsLockedProperty()) {
            return;
        }

        $suffixes = match ($eye) {
            'od' => ['OD'],
            'os' => ['OS'],
            default => ['OD', 'OS'],
        };

        foreach (array_keys(self::NORMAL_EXAM_FINDINGS) as $field) {
            foreach ($suffixes as $suffix) {
                $this->state[$field . $suffix] = '';
            }
        }
    }

    public function startNewConsultation()
    {
        if (!$this->clearance || $this->clearance->payment_status !== 'Paid') {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Payment required before creating consultation']);
            return;
        }

        $this->resetForm();
        $this->activeTab = 'consultation';
        $this->dispatch('init-odq-select');
        $this->dispatch('sync-odq-select', ...['values' => []]);
    }

    /** Opens a visit for editing, keeping refraction typed (not saved yet) for that same visit. */
    private function reopenVisit(int $consultationId): void
    {
        $sameVisit = (int) ($this->refractionLoadedFor ?? $this->consultationID) === $consultationId;
        $typedRefraction = $sameVisit ? array_intersect_key($this->state, array_flip(self::REFRACTION_KEYS)) : [];
        $this->editConsultation($consultationId);
        $this->state = array_merge($this->state, $typedRefraction);
    }

    public function editConsultation($consultationId)
    {
        $this->consultation = Consultations::with(['cartItems.product.category', 'diagnoses', 'addenda.user'])
            ->where('patient_id', $this->patient->id)
            ->findOrFail($consultationId);
        $this->consultationID = $this->consultation->id;
        $this->isEditMode = true;
        $this->clinicalAddendum = '';

        $this->state = $this->consultation->toArray();
        $this->state['odq'] = $this->normalizeOdq($this->state['odq'] ?? []);
        $this->state['odq_details'] = is_array($this->state['odq_details'] ?? null)
            ? $this->state['odq_details']
            : [];
        $this->state['examination_assessments'] = is_array($this->state['examination_assessments'] ?? null)
            ? $this->state['examination_assessments']
            : [];

        $editCartIds = $this->consultation->cartItems->pluck('id')->toArray();
        $editRefundedCartIds = [];
        if (!empty($editCartIds)) {
            $editRefundedCartIds = \App\Models\SaleItem::whereIn('cart_id', $editCartIds)
                ->whereHas('sale', fn($q) => $q->where('is_refunded', true))
                ->pluck('cart_id')
                ->flip()
                ->toArray();
        }

        $this->loadedCartIds = $this->consultation->cartItems->pluck('id')->all();
        $this->productsList = $this->consultation->cartItems->map(function($cartItem) use ($editRefundedCartIds) {
            $isDrug = $this->isDrugProduct($cartItem->product);

            return [
                'cart_id' => $cartItem->id,
                'product_id' => $cartItem->product_id,
                'name' => $cartItem->product->name,
                'batch_number' => $cartItem->product->batch_number ?? null,
                'category_name' => $cartItem->product->category->name ?? null,
                'is_drug' => $isDrug,
                'quantity' => $cartItem->quantity,
                'price' => $cartItem->price,
                'total' => ($cartItem->is_dispensed || $cartItem->purchased) ? 0 : $cartItem->total,
                'eye' => $isDrug ? $this->lineEye(['eye' => $cartItem->eye, 'dosage_form' => $this->cartForm($cartItem)]) : null,
                'frequency' => $isDrug ? $cartItem->frequency : null,
                'duration_value' => $isDrug ? $cartItem->duration_value : null,
                'duration_unit' => $isDrug ? $cartItem->duration_unit : null,
                'instructions' => $isDrug ? $cartItem->instructions : null,
                'taper' => $isDrug && $cartItem->taper,
                'dosage_form' => $isDrug ? $this->cartForm($cartItem) : null,
                'pack_size' => $isDrug ? $cartItem->product?->pack_size : null,
                'dose' => $isDrug && $cartItem->dose !== null ? (float) $cartItem->dose : null,
                'meal_timing' => $isDrug ? $cartItem->meal_timing : null,
                'qty_manual' => true,
                'is_dispensed' => $cartItem->is_dispensed,
                'purchased' => $cartItem->purchased,
                'added_by' => $cartItem->dispensed_by,
                'others_line' => ! self::canChangeLine($cartItem->dispensed_by),
                'dispensed_at' => $cartItem->dispensed_at,
                'status' => $cartItem->status,
                'is_refunded' => isset($editRefundedCartIds[$cartItem->id]),
            ];
        })->toArray();
        $this->loadOutsideDrugs();

        $this->selectedDiagnoses = $this->consultation->diagnoses->map(function($diag) {
            return [
                'id' => $diag->id,
                'name' => $diag->name
            ];
        })->toArray();

        $this->activeTab = 'consultation';
        $this->dispatch('init-odq-select');
        $this->dispatch('sync-odq-select', ...[
            'values' => $this->normalizeOdq($this->state['odq'] ?? []),
        ]);
    }

    private function validateConsultation()
    {
        $validator = Validator::make([
            'chiefComplaint' => $this->state['chiefComplaint'] ?? null,
            'IOPOD'          => $this->state['IOPOD'] ?? null,
            'IOPOS'          => $this->state['IOPOS'] ?? null,
            'diagnoses'      => $this->selectedDiagnoses,
        ], [
            'chiefComplaint' => 'required|string',
            'IOPOD'          => 'nullable|numeric|min:0|max:80',
            'IOPOS'          => 'nullable|numeric|min:0|max:80',
            'diagnoses'      => 'required|array|min:1',
        ]);

        if ($validator->fails()) {
            $section = $validator->errors()->has('chiefComplaint') ? 'history'
                : ($validator->errors()->hasAny(['IOPOD', 'IOPOS']) ? 'examination' : 'management');
            $this->dispatch('scroll-consultation-section', ...['section' => $section]);
        }

        return $validator->validate();
    }

    private function isDrugProduct(?Product $product): bool
    {
        return $product?->isDrugCategory() ?? false;
    }

    private function isDrugPrescriptionItem(array $item): bool
    {
        if (array_key_exists('is_drug', $item)) {
            return (bool) $item['is_drug'];
        }

        $categoryName = strtolower(trim((string) ($item['category_name'] ?? '')));

        if ($categoryName !== '') {
            return in_array($categoryName, ['drug', 'drugs'], true);
        }

        $product = Product::with('category')->find($item['product_id'] ?? null);

        return $this->isDrugProduct($product);
    }

    private function isLockedPrescriptionItem(array $item): bool
    {
        return (bool) ($item['is_dispensed'] ?? false) || (bool) ($item['purchased'] ?? false)
            || ! self::canChangeLine($item['added_by'] ?? null);
    }

    /** Any doctor may change or remove a line until it is sold or dispensed (11 Dec 2026). */
    private static function canChangeLine($addedBy): bool
    {
        return PrescriptionLines::canChange($addedBy, Auth::id());
    }

    private function availableQuantityForPrescriptionItem(array $item): int
    {
        $product = Product::find($item['product_id'] ?? null);

        if (!$product) {
            return 0;
        }

        return $product->maxSupply();
    }

    // ===================================
    // DRUG FORM (24 Nov 2026): drops ask the eye; tablets ask the dose, meal timing and come in strips
    // ===================================

    /** The eye a new line starts with: both eyes for eye drugs and drugs with no form, none for tablets and the like. */
    private function defaultEye(?DosageForm $form): ?string
    {
        return DosageForm::eyeMode($form) === 'required' ? 'Both Eyes' : null;
    }

    /** The eye saved for a line: none for drugs taken by mouth or on the skin. */
    private function lineEye(array $line): ?string
    {
        return match (DosageForm::eyeMode(DrugCourse::form($line))) {
            'none' => null,
            'optional' => ($line['eye'] ?? null) ?: null,
            default => ($line['eye'] ?? null) ?: 'Both Eyes',
        };
    }

    /** Form, dose and meal timing as saved: dose and meal timing only where the form asks for them. */
    private function formFields(array $line): array
    {
        $form = DrugCourse::form($line);
        $dose = is_numeric($line['dose'] ?? null) && (float) $line['dose'] > 0 ? round(min((float) $line['dose'], 9999), 2) : null;
        $meal = \App\Enums\MealTiming::tryFrom((string) ($line['meal_timing'] ?? ''));

        return [
            'dosage_form' => $form?->value,
            'dose' => $form?->asksDose() ? $dose : null,
            'meal_timing' => $form?->asksMealTiming() ? $meal?->value : null,
        ];
    }

    /** The form a saved line was prescribed as, or its product's form for lines saved before forms existed. */
    private function cartForm(Cart $cart): ?string
    {
        return $cart->dosage_form ?: $cart->product?->dosage_form?->value;
    }

    /** Tablets, capsules and syrups need a dose. */
    private function doseIsSet(array $line): bool
    {
        $form = DrugCourse::form($line);
        if (!$form || $form === DosageForm::INJECTION || !$form->asksDose() || $this->formFields($line)['dose'] !== null) return true;

        $this->dispatch('notify', ...['type' => 'error', 'message' => 'Set the dose for ' . ($line['name'] ?? 'the drug') . ' (e.g. 1 ' . ($form === DosageForm::SYRUP ? 'ml' : rtrim($form->unitPlural(), 's')) . ').']);

        return false;
    }

    /**
     * Sets a line's form when its drug has none (or the doctor corrects it). The product gets the form too when it
     * had none, so the next prescription asks the right questions; a form the clinic already set is not overwritten.
     */
    public function setLineForm(string $list, int $index, string $value): void
    {
        $property = $list === 'outside' ? 'outsideDrugs' : 'productsList';
        if (!isset($this->{$property}[$index])) return;
        $line = $this->{$property}[$index];
        if ($property === 'productsList' && ($this->isLockedPrescriptionItem($line) || !$this->isDrugPrescriptionItem($line))) return;

        $form = DosageForm::tryFrom($value);
        $line['dosage_form'] = $form?->value;
        $line['eye'] = $this->lineEye($line + ['eye' => null]);
        if (DosageForm::eyeMode($form) === 'required' && empty($this->{$property}[$index]['eye'])) $line['eye'] = 'Both Eyes';
        $line['dose'] = $form?->asksDose() ? ($line['dose'] ?? null) ?: $form->defaultDose() : null;
        if (!$form?->asksMealTiming()) $line['meal_timing'] = null;
        $this->{$property}[$index] = $line;

        if ($form && !empty($line['product_id'])) {
            $product = Product::find($line['product_id']);
            if ($product && $product->dosage_form === null && $product->isDrugCategory()) {
                $product->update(['dosage_form' => $form]);
                AuditTrail::record('product.dosage_form', "{$product->name} set to {$form->label()} from a prescription", $product, ['dosage_form' => null], ['dosage_form' => $form->value]);
            }
            if ($property === 'productsList') $this->productsList[$index]['pack_size'] = $product?->pack_size;
        }
        if ($property === 'productsList') $this->recalculateStrips($index);
    }

    /** Dose, duration or frequency typed on a line: work out the strips again. */
    public function updatedProductsList($value, string $key): void
    {
        [$index, $field] = array_pad(explode('.', $key, 2), 2, null);
        if (in_array($field, ['dose', 'duration_value', 'duration_unit'], true)) $this->recalculateStrips((int) $index);
    }

    /**
     * Tablets and capsules: sets the quantity to the strips the course needs (dose × times a day × days, rounded
     * up to whole strips), until the doctor types a quantity of their own. Limited to what is in stock.
     */
    private function recalculateStrips(int $index, bool $tell = true): void
    {
        $line = $this->productsList[$index] ?? null;
        if (!$line || ($line['qty_manual'] ?? false) || $this->isLockedPrescriptionItem($line)) return;
        $strips = DrugCourse::strips($line, (int) ($line['pack_size'] ?? 0) ?: null);
        if (!$strips) return;

        $available = $this->availableQuantityForPrescriptionItem($line);
        if ($strips > $available) {
            if ($tell) $this->dispatch('notify', ...['type' => 'warning', 'message' => "The course needs {$strips} strips of {$line['name']} but only {$available} are in stock."]);
            $strips = max(1, $available);
        }
        $this->productsList[$index]['quantity'] = $strips;
        $this->productsList[$index]['total'] = $strips * (float) $this->productsList[$index]['price'];
    }

    /** Drug lines still missing something before the prescription can be saved, for the "Incomplete" badge. */
    public function getIncompleteLinesProperty(): int
    {
        return collect($this->productsList)->filter(function ($item) {
            if ($this->isLockedPrescriptionItem($item) || !$this->isDrugPrescriptionItem($item)) return false;
            $durationValid = ($item['duration_unit'] ?? null) === 'until_finished'
                || (!empty($item['duration_value']) && in_array($item['duration_unit'] ?? null, ['days', 'weeks', 'months'], true));
            $form = DrugCourse::form($item);
            $eyeMissing = DosageForm::eyeMode($form) === 'required' && empty($item['eye']);
            $doseMissing = $form && $form !== DosageForm::INJECTION && $form->asksDose() && $this->formFields($item)['dose'] === null;
            $taperWithoutNote = ($item['taper'] ?? false) && DrugInstructions::clean($item['instructions'] ?? null) === null;

            return empty($item['frequency']) || $eyeMissing || !$durationValid || $doseMissing || $taperWithoutNote;
        })->count();
    }

    /** A drug marked for tapering needs the steps written in its note, or the patient has nothing to follow. */
    private function taperHasNote(array $line): bool
    {
        if (!($line['taper'] ?? false) || DrugInstructions::clean($line['instructions'] ?? null) !== null) return true;

        $this->dispatch('notify', ...['type' => 'error', 'message' => 'Write the taper steps in the note for ' . ($line['name'] ?? 'the drug') . ', e.g. "4 times a day for 1 week, then 3 times a day for 1 week, then stop".']);

        return false;
    }

    /**
     * Quick pick under a drug line: adds the wording to its note. "Taper as directed" also ticks Taper.
     * $list is 'products' (dispensed here) or 'outside' (bought at a pharmacy).
     */
    public function addInstructionChip(string $list, int $index, int $chip): void
    {
        $text = DrugInstructions::CHIPS[$chip] ?? null;
        $property = $list === 'outside' ? 'outsideDrugs' : 'productsList';
        if ($text === null || !isset($this->{$property}[$index])) return;
        if ($property === 'productsList' && ($this->isLockedPrescriptionItem($this->productsList[$index]) || !$this->isDrugPrescriptionItem($this->productsList[$index]))) return;

        $this->{$property}[$index]['instructions'] = DrugInstructions::append($this->{$property}[$index]['instructions'] ?? null, $text);
        if ($chip === 0) $this->{$property}[$index]['taper'] = true;
    }

    private function validatePrescriptionItems(): bool
    {
        foreach ($this->productsList as $item) {
            if (!$this->isLockedPrescriptionItem($item) && $this->isDrugPrescriptionItem($item)) {
                $durationValue = filter_var($item['duration_value'] ?? null, FILTER_VALIDATE_INT);
                $durationUnit = $item['duration_unit'] ?? null;

                $durationIsValid = $durationUnit === 'until_finished'
                    || ($durationValue !== false && $durationValue >= 1 && in_array($durationUnit, ['days', 'weeks', 'months'], true));

                $eyeMissing = DosageForm::eyeMode(DrugCourse::form($item)) === 'required' && empty($item['eye']);
                if (empty($item['frequency']) || $eyeMissing || !$durationIsValid) {
                    $this->dispatch('notify', ...['type' => 'error', 'message' => 'Please set ' . ($eyeMissing ? 'eye, ' : '') . 'frequency, and a valid treatment duration for ' . ($item['name'] ?? 'every drug')]);
                    return false;
                }
                if (!$this->doseIsSet($item)) return false;
                if (!$this->taperHasNote($item)) return false;
            }
        }

        // Drugs bought outside: eye is optional (tablets, capsules), frequency and duration are not.
        foreach ($this->outsideDrugs as $drug) {
            $durationValue = filter_var($drug['duration_value'] ?? null, FILTER_VALIDATE_INT);
            $durationUnit = $drug['duration_unit'] ?? null;
            $durationIsValid = $durationUnit === 'until_finished'
                || ($durationValue !== false && $durationValue >= 1 && $durationValue <= 999 && in_array($durationUnit, ['days', 'weeks', 'months'], true));
            $eyeIsValid = empty($drug['eye']) || \App\Enums\EyeLaterality::tryFrom($drug['eye']);

            if (trim((string) ($drug['name'] ?? '')) === '' || empty($drug['frequency']) || !$durationIsValid || !$eyeIsValid) {
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'Set the frequency and how long to take it for each drug to buy outside: ' . ($drug['name'] ?? '')]);
                return false;
            }
            if (!$this->taperHasNote($drug) || !$this->doseIsSet($drug)) return false;
        }

        return true;
    }

    private function normalizeOdq($odq): array
    {
        if (is_string($odq)) {
            $odq = array_filter(array_map('trim', explode(',', $odq)));
        }

        if (!is_array($odq)) {
            return [];
        }

        return collect($odq)
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->unique(fn ($item) => strtolower($item))
            ->values()
            ->toArray();
    }

    private function normalizeOdqDetails(): array
    {
        $selected = $this->normalizeOdq($this->state['odq'] ?? []);
        $details = is_array($this->state['odq_details'] ?? null) ? $this->state['odq_details'] : [];

        return collect($selected)->mapWithKeys(function (string $symptom) use ($details) {
            $key = md5(mb_strtolower($symptom));
            $detail = is_array($details[$key] ?? null) ? $details[$key] : collect($details)->first(
                fn ($candidate) => is_array($candidate)
                    && mb_strtolower(trim((string) ($candidate['symptom'] ?? ''))) === mb_strtolower($symptom),
                []
            );
            $severity = in_array($detail['severity'] ?? null, ['+', '++', '+++'], true) ? $detail['severity'] : null;
            $eye = in_array($detail['eye'] ?? null, ['OD', 'OS', 'OU'], true) ? $detail['eye'] : null;

            if (!$severity && !$eye) {
                return [];
            }

            return [$key => [
                'symptom' => $symptom,
                'severity' => $severity,
                'eye' => $eye,
            ]];
        })->all();
    }

    private function normalizeExaminationAssessments(): array
    {
        $allowedFields = ['vaOD6m','vaOS6m','vaODph','vaOSph','vaODcc','vaOScc','IOPOD','IOPOS','lidsOD','lidsOS','conjunctivaOD','conjunctivaOS','corneaOD','corneaOS','irisOD','irisOS','pupilOD','pupilOS','acOD','acOS','lensOD','lensOS','vitreousOD','vitreousOS','fundusOD','fundusOS','cdrOD','cdrOS'];
        $assessments = is_array($this->state['examination_assessments'] ?? null) ? $this->state['examination_assessments'] : [];

        return collect($assessments)
            ->only($allowedFields)
            ->filter(fn ($value) => in_array($value, ['normal', 'abnormal', 'uncertain'], true))
            ->all();
    }
    
    public function createConsultation()
    {
        if ($block = $this->newVisitBlock) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => $block['title'].'. '.$block['body']]);
            return;
        }
        $this->normalizeProductQuantities();
        $validatedData = $this->validateConsultation();

        if (!$this->validatePrescriptionItems()) {
            return;
        }

        DB::beginTransaction();
        try {
            $consultationData = [
                'clearance_id' => $this->clearance->id,
                'patient_id'   => $this->clearance->patient_id,
                'user_id'      => Auth::id(),
                'chiefComplaint' => $validatedData['chiefComplaint'],
                'IOPOD'          => $validatedData['IOPOD'],
                'IOPOS'          => $validatedData['IOPOS'],
                'prescribed_products' => $this->productsList,
                'others'        => $this->state['others'] ?? null,
                'odq'           => $this->normalizeOdq($this->state['odq'] ?? []),
                'odq_details'   => $this->normalizeOdqDetails(),
                'examination_assessments' => $this->normalizeExaminationAssessments(),
                'vaOD6m'        => $this->state['vaOD6m'] ?? null,
                'vaOS6m'        => $this->state['vaOS6m'] ?? null,
                'vaODph'        => $this->state['vaODph'] ?? null,
                'vaOSph'        => $this->state['vaOSph'] ?? null,
                'vaODcc'        => $this->state['vaODcc'] ?? null,
                'vaOScc'        => $this->state['vaOScc'] ?? null,
                'lidsOD'        => $this->state['lidsOD'] ?? null,
                'lidsOS'        => $this->state['lidsOS'] ?? null,
                'conjunctivaOD' => $this->state['conjunctivaOD'] ?? null,
                'conjunctivaOS' => $this->state['conjunctivaOS'] ?? null,
                'corneaOD'      => $this->state['corneaOD'] ?? null,
                'corneaOS'      => $this->state['corneaOS'] ?? null,
                'irisOD'        => $this->state['irisOD'] ?? null,
                'irisOS'        => $this->state['irisOS'] ?? null,
                'pupilOD'       => $this->state['pupilOD'] ?? null,
                'pupilOS'       => $this->state['pupilOS'] ?? null,
                'acOD'          => $this->state['acOD'] ?? null,
                'acOS'          => $this->state['acOS'] ?? null,
                'lensOD'        => $this->state['lensOD'] ?? null,
                'lensOS'        => $this->state['lensOS'] ?? null,
                'vitreousOD'    => $this->state['vitreousOD'] ?? null,
                'vitreousOS'    => $this->state['vitreousOS'] ?? null,
                'fundusOD'      => $this->state['fundusOD'] ?? null,
                'fundusOS'      => $this->state['fundusOS'] ?? null,
                'cdrOD'         => $this->state['cdrOD'] ?? null,
                'cdrOS'         => $this->state['cdrOS'] ?? null,
                'notes'         => $this->state['notes'] ?? null,
                'drugs'         => $this->state['drugs'] ?? null,
            ];

            $consultation = Consultations::create($consultationData);
            $this->consultationCount++;
            
            $diagnosisIds = collect($this->selectedDiagnoses)->pluck('id')->toArray();
            $consultation->diagnoses()->sync($diagnosisIds);
            
            $this->consultationID = $consultation->id;

            foreach ($this->productsList as $productItem) {
                $isDrug = $this->isDrugPrescriptionItem($productItem);

                $cartItem = Cart::create([
                    'patient_id' => $this->clearance->patient_id,
                    'dispensed_by' => Auth::id(),
                    'consultation_id' => $consultation->id,
                    'product_id' => $productItem['product_id'],
                    'quantity' => $productItem['quantity'],
                    'price' => $productItem['price'],
                    'total' => $productItem['total'],
                    'eye' => $isDrug ? $this->lineEye($productItem) : null,
                    'frequency' => $isDrug ? ($productItem['frequency'] ?? null) : null,
                    'duration_value' => $isDrug ? ($productItem['duration_value'] ?? null) : null,
                    'duration_unit' => $isDrug ? ($productItem['duration_unit'] ?? null) : null,
                    'instructions' => $isDrug ? DrugInstructions::clean($productItem['instructions'] ?? null) : null,
                    'taper' => $isDrug && ($productItem['taper'] ?? false),
                    'dosage_form' => $isDrug ? $this->formFields($productItem)['dosage_form'] : null,
                    'dose' => $isDrug ? $this->formFields($productItem)['dose'] : null,
                    'meal_timing' => $isDrug ? $this->formFields($productItem)['meal_timing'] : null,
                    'status' => 'pending',
                    'is_dispensed' => false,
                    'purchased' => false,
                ]);

                foreach ($this->productsList as $index => $item) {
                    if ((int) ($item['product_id'] ?? 0) === (int) $productItem['product_id']
                        && empty($this->productsList[$index]['cart_id'])) {
                        $this->productsList[$index]['cart_id'] = $cartItem->id;
                        break;
                    }
                }
            }

            $consultation->update(['prescribed_products' => $this->productsList]);
            $this->syncOutsideDrugs($consultation);

            $this->clearance->update(['doctor_status' => true]);

            AuditTrail::record(
                'consultation.created',
                'Created consultation #' . $consultation->id,
                $consultation,
                [],
                ['chiefComplaint' => $consultation->chiefComplaint, 'items' => count($this->productsList)],
                $this->patient->id
            );

            DB::commit();

            $this->checkAndUpdateClearance();
            $this->dispatch('consultation-form-clean');
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Consultation saved successfully.']);

            $savedConsultationId = $consultation->id;
            // Refraction typed before the consultation was saved stays in the form for this visit.
            $typedRefraction = array_intersect_key($this->state, array_flip(self::REFRACTION_KEYS));
            $this->resetForm();
            $this->state = array_merge($this->state, $typedRefraction);
            $this->consultationID = $savedConsultationId;  // preserve so Management tab works
            // Show the saved items: an empty list here made the next prescription save delete them.
            $this->reloadProductsListFromDatabase();
            // On through the visit: Consultation → Refraction → Management → Clinical Documents (9 Dec 2026).
            $this->switchTab('refraction');

        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to create consultation: ' . $e->getMessage()]);
            \Log::error('Consultation error: ' . $e->getMessage());
        }
    }

    public function updateConsultation()
    {
        $this->normalizeProductQuantities();
        if ($this->consultationFieldsLocked) {
            $this->addClinicalAddendum();
            return;
        }

        $validatedData = $this->validateConsultation();

        if (!$this->validatePrescriptionItems()) {
            return;
        }

        DB::beginTransaction();
        try {
            // Strip relationship/ownership keys — never allow mass-overwrite of these
            $safeState = array_diff_key($this->state, array_flip([
                'patient_id', 'user_id', 'clearance_id', 'id', 'created_at', 'updated_at',
            ]));

            $updateData = array_merge($safeState, [
                'chiefComplaint' => $validatedData['chiefComplaint'],
                'IOPOD'          => $validatedData['IOPOD'],
                'IOPOS'          => $validatedData['IOPOS'],
                'odq'            => $this->normalizeOdq($this->state['odq'] ?? []),
                'odq_details'    => $this->normalizeOdqDetails(),
                'examination_assessments' => $this->normalizeExaminationAssessments(),
            ]);

            $oldValues = $this->consultation->only([
                'chiefComplaint', 'IOPOD', 'IOPOS', 'vaOD6m', 'vaOS6m', 'vaODph', 'vaOSph', 'vaODcc', 'vaOScc', 'notes', 'others', 'odq',
            ]);

            $this->consultation->update($updateData);

            $diagnosisIds = collect($this->selectedDiagnoses)->pluck('id')->toArray();
            $this->consultation->diagnoses()->sync($diagnosisIds);

            $existingCartIds = $this->consultation->cartItems->pluck('id')->toArray();
            $updatedCartIds = [];

            foreach ($this->productsList as $index => $productItem) {
                $isDrug = $this->isDrugPrescriptionItem($productItem);

                if (isset($productItem['cart_id'])) {
                    $cartItem = Cart::find($productItem['cart_id']);
                    
                    if ($cartItem && !$cartItem->is_dispensed && !$cartItem->purchased && self::canChangeLine($cartItem->dispensed_by)) {
                        $cartItem->update([
                            'quantity' => $productItem['quantity'],
                            'price' => $productItem['price'],
                            'total' => $productItem['total'],
                            'eye' => $isDrug ? $this->lineEye($productItem) : null,
                            'frequency' => $isDrug ? ($productItem['frequency'] ?? null) : null,
                            'duration_value' => $isDrug ? ($productItem['duration_value'] ?? null) : null,
                            'duration_unit' => $isDrug ? ($productItem['duration_unit'] ?? null) : null,
                            'instructions' => $isDrug ? DrugInstructions::clean($productItem['instructions'] ?? null) : null,
                            'taper' => $isDrug && ($productItem['taper'] ?? false),
                            'dosage_form' => $isDrug ? $this->formFields($productItem)['dosage_form'] : null,
                            'dose' => $isDrug ? $this->formFields($productItem)['dose'] : null,
                            'meal_timing' => $isDrug ? $this->formFields($productItem)['meal_timing'] : null,
                        ]);
                        $updatedCartIds[] = $cartItem->id;
                    } elseif ($cartItem && ($cartItem->is_dispensed || $cartItem->purchased || ! self::canChangeLine($cartItem->dispensed_by))) {
                        $updatedCartIds[] = $cartItem->id;
                    }
                } else {
                    $newCartItem = Cart::create([
                        'patient_id' => $this->clearance->patient_id,
                        'dispensed_by' => Auth::id(),
                        'consultation_id' => $this->consultation->id,
                        'product_id' => $productItem['product_id'],
                        'quantity' => $productItem['quantity'],
                        'price' => $productItem['price'],
                        'total' => $productItem['total'],
                        'eye' => $isDrug ? $this->lineEye($productItem) : null,
                        'frequency' => $isDrug ? ($productItem['frequency'] ?? null) : null,
                        'duration_value' => $isDrug ? ($productItem['duration_value'] ?? null) : null,
                        'duration_unit' => $isDrug ? ($productItem['duration_unit'] ?? null) : null,
                        'instructions' => $isDrug ? DrugInstructions::clean($productItem['instructions'] ?? null) : null,
                        'taper' => $isDrug && ($productItem['taper'] ?? false),
                        'dosage_form' => $isDrug ? $this->formFields($productItem)['dosage_form'] : null,
                        'dose' => $isDrug ? $this->formFields($productItem)['dose'] : null,
                        'meal_timing' => $isDrug ? $this->formFields($productItem)['meal_timing'] : null,
                        'status' => 'pending',
                        'is_dispensed' => false,
                        'purchased' => false,
                    ]);
                    $updatedCartIds[] = $newCartItem->id;
                    $this->productsList[$index]['cart_id'] = $newCartItem->id;
                }
            }

            $cartItemsToDelete = array_intersect(array_diff($existingCartIds, $updatedCartIds), $this->loadedCartIds);
            Cart::whereIn('id', $cartItemsToDelete)
                ->where('is_dispensed', false)
                ->where('purchased', false)
                ->get(['id'])
                ->each->delete();

            $this->consultation->update([
                'prescribed_products' => $this->productsList,
            ]);
            $this->syncOutsideDrugs($this->consultation);

            AuditTrail::record(
                'consultation.updated',
                'Updated consultation #' . $this->consultation->id,
                $this->consultation,
                $oldValues,
                [
                    'chiefComplaint' => $this->consultation->chiefComplaint,
                    'IOPOD' => $this->consultation->IOPOD,
                    'IOPOS' => $this->consultation->IOPOS,
                    'items' => count($this->productsList),
                ],
                $this->patient->id
            );

            DB::commit();

            $this->dispatch('consultation-form-clean');
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Consultation updated successfully.']);

            $savedConsultationId = $this->consultation->id;
            $typedRefraction = array_intersect_key($this->state, array_flip(self::REFRACTION_KEYS));
            $this->resetForm();
            $this->state = array_merge($this->state, $typedRefraction);
            $this->consultationID = $savedConsultationId;  // preserve so Management tab works
            $this->reloadProductsListFromDatabase();
            $this->switchTab('refraction');

        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to update: ' . $e->getMessage()]);
            \Log::error('Consultation Update Error: ' . $e->getMessage());
        }
    }

    private function addClinicalAddendum(): void
    {
        $this->validate([
            'clinicalAddendum' => 'required|string|min:2',
        ]);

        DB::beginTransaction();
        try {
            $note = ConsultationNote::create([
                'consultation_id' => $this->consultation->id,
                'patient_id' => $this->consultation->patient_id,
                'user_id' => Auth::id(),
                'note_type' => 'clinical_addendum',
                'note' => $this->clinicalAddendum,
            ]);

            AuditTrail::record(
                'consultation.addendum_added',
                'Added clinical addendum to consultation #' . $this->consultation->id,
                $note,
                [],
                ['note' => $note->note, 'note_type' => $note->note_type],
                $this->patient->id
            );

            DB::commit();

            $this->consultation->load('addenda.user');
            $this->clinicalAddendum = '';
            $this->resetValidation(['clinicalAddendum']);
            $this->dispatch('consultation-form-clean');
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Clinical addendum added successfully.']);
        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to add clinical addendum: ' . $e->getMessage()]);
        }
    }
    
    private function checkAndUpdateClearance()
    {
        $availableClearance = CashierPatientClearance::where('patient_id', $this->patient->id)
            ->where('payment_status', 'Paid')
            ->where('doctor_status', false)
            ->orderBy('created_at', 'desc')
            ->first();

        if ($availableClearance) {
            $this->clearance = $availableClearance;
            $this->dispatch('notify', ...['type' => 'success', 'message' => 'Consultation saved. Switched to available clearance.']);
        } else {
            $this->clearance->refresh();
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'Consultation saved. No unused clearance available - tabs locked.']);
        }
    }

    public function cancelAndGoBack()
    {
        $this->resetForm();
        $this->activeTab = 'history';
        $this->dispatch('refraction-form-clean');
    }

    // ===================================
    // REFRACTION MANAGEMENT
    // ===================================

    public function loadRefractionData($consultationId)
    {
        $consultation = Consultations::with(['refraction.lensOrder', 'refraction.dispensingAuthorizedBy'])
            ->where('patient_id', $this->patient->id)
            ->findOrFail($consultationId);
        $this->consultationID = $consultation->id;
        $this->consultation = $consultation;
        $this->refractionSection = 'objective';
        $this->refractionCorrectionReason = '';

        // Refraction typed but not saved yet stays when the doctor returns to this visit's refraction
        // (e.g. after saving the consultation); a different visit, or one already refracted, loads its own.
        $keepTyped = !$consultation->refraction
            && in_array($this->refractionLoadedFor, [null, $consultation->id], true);
        if (!$keepTyped) {
            $this->state = array_diff_key($this->state, array_flip(self::REFRACTION_KEYS));
        }
        $this->refractionLoadedFor = $consultation->id;

        if ($consultation->refraction) {
            $this->state = array_merge($this->state, $consultation->refraction->toArray());
        }

        $this->loadLensProductsForRefraction();
        $this->adoptSavedRefractionLens();

        $this->activeTab = 'refraction';
    }

    public function saveRefraction()
    {
        $mode = $this->refractionMode;
        if ($mode === 'locked') {
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'This prescription is locked because the glasses made from it have been sent to the lab. Use a clinical addendum for later findings.']);
            return;
        }

        try {
            $this->validate([
                'refractionCorrectionReason' => $mode === 'correction' ? 'required|string|min:5|max:1000' : 'nullable',
            ], [
                'refractionCorrectionReason.required' => 'Say why the refraction is being corrected.',
                'refractionCorrectionReason.min' => 'Say why the refraction is being corrected (a few words at least).',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->refractionSection = 'dispensing';
            $this->dispatch('focus-refraction-error', field: 'refractionCorrectionReason');
            throw $e;
        }

        try {
            $this->validate([
                'state.pd' => 'nullable|required_if:state.dispensing_required,true|numeric|between:35,85',
                'state.lensType' => 'nullable|required_if:state.dispensing_required,true|string',
                'state.objective_method' => 'nullable|in:auto_refraction,retinoscopy,cycloplegic_refraction,other',
                'state.objective_od_sphere' => 'nullable|numeric|between:-20,20|multiple_of:0.25',
                'state.objective_od_cylinder' => 'nullable|numeric|multiple_of:0.25',
                'state.objective_od_axis' => ['nullable', 'integer', 'between:1,180', \Illuminate\Validation\Rule::requiredIf(fn () => (float) ($this->state['objective_od_cylinder'] ?? 0) !== 0.0)],
                'state.objective_od_va' => 'nullable|string|max:20',
                'state.objective_os_sphere' => 'nullable|numeric|between:-20,20|multiple_of:0.25',
                'state.objective_os_cylinder' => 'nullable|numeric|multiple_of:0.25',
                'state.objective_os_axis' => ['nullable', 'integer', 'between:1,180', \Illuminate\Validation\Rule::requiredIf(fn () => (float) ($this->state['objective_os_cylinder'] ?? 0) !== 0.0)],
                'state.objective_os_va' => 'nullable|string|max:20',
                'state.objective_notes' => 'nullable|string|max:2000',
                'state.subjective_od_sphere' => 'nullable|required_if:state.dispensing_required,true|required_with:state.subjective_od_cylinder,state.subjective_od_add,state.subjective_od_bcva|numeric|between:-20,20|multiple_of:0.25',
                'state.subjective_od_cylinder' => 'nullable|numeric|multiple_of:0.25',
                'state.subjective_od_axis' => ['nullable', 'integer', 'between:1,180', \Illuminate\Validation\Rule::requiredIf(fn () => (float) ($this->state['subjective_od_cylinder'] ?? 0) !== 0.0)],
                'state.subjective_od_add' => 'nullable|numeric|between:0.5,4|multiple_of:0.25',
                'state.subjective_od_bcva' => 'nullable|required_if:state.dispensing_required,true|string|max:20',
                'state.subjective_os_sphere' => 'nullable|required_if:state.dispensing_required,true|required_with:state.subjective_os_cylinder,state.subjective_os_add,state.subjective_os_bcva|numeric|between:-20,20|multiple_of:0.25',
                'state.subjective_os_cylinder' => 'nullable|numeric|multiple_of:0.25',
                'state.subjective_os_axis' => ['nullable', 'integer', 'between:1,180', \Illuminate\Validation\Rule::requiredIf(fn () => (float) ($this->state['subjective_os_cylinder'] ?? 0) !== 0.0)],
                'state.subjective_os_add' => 'nullable|numeric|between:0.5,4|multiple_of:0.25',
                'state.subjective_os_bcva' => 'nullable|required_if:state.dispensing_required,true|string|max:20',
                'state.subjective_notes' => 'nullable|string|max:2000',
                'state.dispensing_required' => 'nullable|boolean',
                'state.refractionOD_near_va' => 'nullable|string|max:20',
                'state.refractionOS_near_va' => 'nullable|string|max:20',
                'state.refractionnotes' => 'nullable|string|max:2000',
            ], [
                'state.pd.required_if' => 'Enter the P.D. when glasses are to be dispensed.',
                'state.lensType.required_if' => 'Choose the lens type and coating when glasses are to be dispensed.',
            ], [
                'state.pd' => 'P.D.',
                'state.lensType' => 'lens type',
                'state.objective_od_sphere' => 'Objective OD (right eye) sphere',
                'state.objective_od_cylinder' => 'Objective OD (right eye) cylinder',
                'state.objective_os_sphere' => 'Objective OS (left eye) sphere',
                'state.objective_os_cylinder' => 'Objective OS (left eye) cylinder',
                'state.subjective_od_sphere' => 'OD (right eye) sphere',
                'state.subjective_od_cylinder' => 'OD (right eye) cylinder',
                'state.subjective_od_add' => 'OD (right eye) ADD',
                'state.subjective_os_sphere' => 'OS (left eye) sphere',
                'state.subjective_os_cylinder' => 'OS (left eye) cylinder',
                'state.subjective_os_add' => 'OS (left eye) ADD',
                'state.objective_od_axis' => 'Objective OD (right eye) axis',
                'state.objective_os_axis' => 'Objective OS (left eye) axis',
                'state.subjective_od_axis' => 'Subjective OD (right eye) axis',
                'state.subjective_os_axis' => 'Subjective OS (left eye) axis',
                'state.subjective_od_bcva' => 'OD best corrected visual acuity (BCVA)',
                'state.subjective_os_bcva' => 'OS best corrected visual acuity (BCVA)',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            $field = array_key_first($e->errors());
            $this->refractionSection = str_starts_with($field, 'state.objective_')
                ? 'objective'
                : (str_starts_with($field, 'state.subjective_') ? 'subjective' : 'dispensing');
            $this->dispatch('focus-refraction-error', field: $field);
            throw $e;
        }

        // Objective alone may be saved before the subjective is done, but not an empty refraction.
        $hasPower = collect(['objective_od_sphere', 'objective_os_sphere', 'objective_od_cylinder', 'objective_os_cylinder', 'subjective_od_sphere', 'subjective_os_sphere'])
            ->contains(fn ($key) => filled($this->state[$key] ?? null));
        if (! $hasPower) {
            $this->refractionSection = 'objective';
            $this->addError('state.objective_od_sphere', 'Enter the objective or subjective findings before saving.');
            $this->dispatch('focus-refraction-error', field: 'state.objective_od_sphere');
            return;
        }

        if (config('tenancy.enabled')) {
            $incoming=collect($this->documentFiles)->sum(fn($file)=>(int)$file->getSize());
            try { app(\App\Services\SubscriptionQuotaService::class)->assertStorageAvailable(app(\App\Support\Tenancy\TenantContext::class)->requireClinic(),$incoming); }
            catch (\Illuminate\Validation\ValidationException $e) { $this->addError('documentFiles',$e->errors()['subscription'][0]); return; }
        }

        // A refraction belongs to a saved consultation; without one (no service request today) there is nothing to attach it to.
        if (! $this->consultationID) {
            $this->dispatch('notify', ...['type' => 'error', 'message' => ($this->newVisitBlock['title'] ?? 'No consultation yet').'. Save the consultation first, or open an earlier visit from Previous Visits.']);
            return;
        }

        DB::beginTransaction();
        try {
            // Serialize prescription changes with spectacle-order creation. The
            // in-transaction check is authoritative and closes the race between
            // a doctor saving and dispensing staff creating an order.
            $existingRefraction = Refractions::where('consultation_id', $this->consultationID)
                ->lockForUpdate()
                ->first();

            if ($existingRefraction && LensOrder::lockingRefraction($existingRefraction->id)) {
                DB::rollBack();
                $this->dispatch('notify', ...['type' => 'error', 'message' => 'This prescription is locked because the glasses made from it have been sent to the lab. Use a clinical addendum for later findings.']);
                return;
            }

            // Re-checked under the lock: the author's 24 hours may have run out since the page loaded.
            $isCorrection = $existingRefraction && !$existingRefraction->editableFreelyBy(Auth::id());
            if ($isCorrection && trim((string) $this->refractionCorrectionReason) === '') {
                DB::rollBack();
                $this->addError('refractionCorrectionReason', 'Say why the refraction is being corrected.');
                return;
            }

            $refractionData = [
                'consultation_id' => $this->consultationID,
                // The refraction keeps whoever recorded it; later changes are corrections under their own name.
                'user_id' => $existingRefraction?->user_id ?? Auth::id(),
                'pd' => $this->state['pd'] ?? null,
                'lensType' => $this->state['lensType'] ?? null,
                'objective_method' => $this->state['objective_method'] ?? null,
                'objective_od_sphere' => $this->state['objective_od_sphere'] ?? null,
                'objective_od_cylinder' => $this->state['objective_od_cylinder'] ?? null,
                'objective_od_axis' => $this->state['objective_od_axis'] ?? null,
                'objective_od_va' => $this->state['objective_od_va'] ?? null,
                'objective_os_sphere' => $this->state['objective_os_sphere'] ?? null,
                'objective_os_cylinder' => $this->state['objective_os_cylinder'] ?? null,
                'objective_os_axis' => $this->state['objective_os_axis'] ?? null,
                'objective_os_va' => $this->state['objective_os_va'] ?? null,
                'objective_notes' => $this->state['objective_notes'] ?? null,
                'subjective_od_sphere' => $this->state['subjective_od_sphere'] ?? null,
                'subjective_od_cylinder' => $this->state['subjective_od_cylinder'] ?? null,
                'subjective_od_axis' => $this->state['subjective_od_axis'] ?? null,
                'subjective_od_add' => $this->state['subjective_od_add'] ?? null,
                'subjective_od_bcva' => $this->state['subjective_od_bcva'] ?? null,
                'subjective_os_sphere' => $this->state['subjective_os_sphere'] ?? null,
                'subjective_os_cylinder' => $this->state['subjective_os_cylinder'] ?? null,
                'subjective_os_axis' => $this->state['subjective_os_axis'] ?? null,
                'subjective_os_add' => $this->state['subjective_os_add'] ?? null,
                'subjective_os_bcva' => $this->state['subjective_os_bcva'] ?? null,
                'subjective_notes' => $this->state['subjective_notes'] ?? null,
                'dispensing_required' => (bool) ($this->state['dispensing_required'] ?? false),
                'dispensing_authorized_by' => ($this->state['dispensing_required'] ?? false) ? ($existingRefraction?->dispensing_authorized_by ?? Auth::id()) : null,
                'dispensing_authorized_at' => ($this->state['dispensing_required'] ?? false) ? ($existingRefraction?->dispensing_authorized_at ?? now()) : null,
                // Keep legacy columns populated for job cards and older reports.
                'refractionOD' => Refractions::formatPrescription($this->state['subjective_od_sphere'] ?? null, $this->state['subjective_od_cylinder'] ?? null, $this->state['subjective_od_axis'] ?? null),
                'refractionOS' => Refractions::formatPrescription($this->state['subjective_os_sphere'] ?? null, $this->state['subjective_os_cylinder'] ?? null, $this->state['subjective_os_axis'] ?? null),
                'refractionOD_distance_va' => $this->state['subjective_od_bcva'] ?? '',
                'refractionOD_ADD' => $this->state['subjective_od_add'] ?? null,
                'refractionOD_near_va' => $this->state['refractionOD_near_va'] ?? null,
                'refractionOS_distance_va' => $this->state['subjective_os_bcva'] ?? '',
                'refractionOS_ADD' => $this->state['subjective_os_add'] ?? null,
                'refractionOS_near_va' => $this->state['refractionOS_near_va'] ?? null,
                'refractionnotes' => $this->state['refractionnotes'] ?? null,
            ];

            // Blank boxes arrive as '' and must be stored as null in the number columns.
            foreach ($refractionData as $key => $value) {
                if ($value === '' && preg_match('/_(sphere|cylinder|axis|add)$|^pd$/', $key)) $refractionData[$key] = null;
            }

            $before = $existingRefraction ? clone $existingRefraction : null;
            $savedRefraction = Refractions::updateOrCreate(
                ['consultation_id' => $this->consultationID],
                $refractionData
            );
            $savedRefraction->refresh();

            if ($isCorrection) {
                // What the clinician typed, compared as stored (casts applied); the legacy text columns follow from them.
                $fields = array_keys(\App\Models\RefractionCorrection::LABELS);
                $changed = collect($fields)->filter(fn ($f) => (string) $before->getAttribute($f) !== (string) $savedRefraction->getAttribute($f))->values();
                if ($changed->isEmpty()) {
                    DB::rollBack();
                    $this->dispatch('notify', ...['type' => 'info', 'message' => 'Nothing was changed, so no correction was saved.']);
                    return;
                }
                $correction = \App\Models\RefractionCorrection::create([
                    'refraction_id' => $savedRefraction->id, 'user_id' => Auth::id(), 'reason' => trim($this->refractionCorrectionReason),
                    'old_values' => $changed->mapWithKeys(fn ($f) => [$f => $before->getAttribute($f)])->all(),
                    'new_values' => $changed->mapWithKeys(fn ($f) => [$f => $savedRefraction->getAttribute($f)])->all(),
                ]);
                AuditTrail::record(
                    'refraction.corrected',
                    'Corrected refraction for ' . $this->patient->name . ': ' . Str::limit($correction->reason, 150),
                    $savedRefraction,
                    $correction->old_values,
                    $correction->new_values + ['reason' => $correction->reason],
                    $this->patient->id
                );
            } else {
                AuditTrail::record(
                    ($refractionData['dispensing_required'] ? 'refraction.dispensing_authorized' : 'refraction.saved'),
                    ($refractionData['dispensing_required'] ? 'Authorized spectacle dispensing for ' : 'Saved refraction for ') . $this->patient->name,
                    $savedRefraction,
                    $before?->toArray() ?? [],
                    $savedRefraction->toArray(),
                    $this->patient->id
                );
            }

            // The lens picked for dispensing is stored with the refraction, so it reaches the cashier
            // even if the prescription is never saved separately (it used to live only on screen).
            $lensStored = $refractionData['dispensing_required'] && $this->storeRefractionLensLine();

            // Orders made from it that have not gone to the lab yet take the new values.
            $ordersUpdated = LensOrder::refreshPrescriptionFrom($savedRefraction->fresh());

            DB::commit();

            $this->refractionCorrectionReason = '';
            $this->dispatch('notify', ...['type' => 'success', 'message' => ($isCorrection ? 'Refraction corrected. The earlier values are kept in its history.' : 'Refraction data saved successfully')
                . ($lensStored ? ' The lens is on the prescription for the cashier.' : '')
                . ($ordersUpdated ? ' The spectacle order made from it now has the new prescription; its history asks the desk to check the lens.' : '')]);
            $this->dispatch('refraction-form-clean');
            // On through the visit: the lens chosen here is already on the Management tab's prescription.
            $this->switchTab('prescription');
        } catch (\Exception $e) {
            DB::rollBack();
            $this->dispatch('notify', ...['type' => 'error', 'message' => 'Failed to save refraction: ' . $e->getMessage()]);
        }
    }

    public function updatedStateLensType($value)
    {
        $this->loadLensProductsForRefraction();
    }

    private function loadLensProductsForRefraction(): void
    {
        // With the front desk pricing lenses (Settings → Prescribing) the doctor names the lens type only.
        if (!empty($this->state['lensType'] ?? null) && !\App\Support\Clinical\PrescribingRules::deskPricesLenses()) {
            $this->lensProducts = Product::whereHas('category', function($query) {
                $query->where('name', 'Lenses');
            })
            ->where('selling_price', '>', 0)
            ->inStock()
            ->get();
        } else {
            $this->lensProducts = [];
        }
    }

    /**
     * "Lens wanted" (14 Dec 2026): one list of the clinic's lenses with their stock. A lens ("p{id}") goes on the
     * visit's bill and names the lens type; "t{name}" names a lens type only, with no lens on the bill.
     */
    public function chooseLensWanted(string $value): void
    {
        if (str_starts_with($value, 'p') && ctype_digit(substr($value, 1))) {
            $product = Product::find((int) substr($value, 1));
            if (! $product) return;
            if (! $product->canSupply()) {
                $this->dispatch('notify', ...['type' => 'warning', 'message' => $product->name.' is out of stock. Choose another lens, or the lens type only.']);
                return;
            }
            $this->state['lensType'] = $product->name;
            $this->loadLensProductsForRefraction();
            $this->selectLensProduct($product->id);
            return;
        }
        if (str_starts_with($value, 't')) {
            if ($this->refractionLensProductId) $this->selectLensProduct('');
            $this->state['lensType'] = substr($value, 1);
            $this->loadLensProductsForRefraction();
        }
    }

    /** The till changed the doctor's lens on this visit: what it was, what it became and why (Settings → Prescribing). */
    public function lensChangeNote(): ?string
    {
        return $this->consultationID ? Refractions::where('consultation_id', $this->consultationID)->value('lens_change_note') : null;
    }

    /** Under "Lens wanted": the chosen lens's stock here and, for these powers, at the clinic's lab branch. */
    public function lensWantedSummary(): ?string
    {
        $product = $this->refractionLensProductId ? Product::find($this->refractionLensProductId) : null;

        return $product ? app(\App\Services\Optical\InHouseLensService::class)->summary($product, \App\Services\Optical\InHouseLensService::rx($this->state)) : null;
    }

    /** Lens availability (14 Dec 2026): where the doctor looks, the result, and the prescription it was for. A look only: nothing is held. */
    public string $lensCheckSource = '';
    public array $lensAvailability = [];
    public string $lensAvailabilityFor = '';

    /** The prescription and place the shown availability belongs to; a new one means check again. */
    public function lensAvailabilityKey(): string
    {
        $rx = \App\Services\Optical\InHouseLensService::rx($this->state);
        unset($rx['pd']);

        return md5(json_encode([$this->lensCheckSource, $rx, (string) ($this->state['lensType'] ?? '')]));
    }

    public function checkLensAvailability(bool $again = false): void
    {
        $service = app(\App\Services\Optical\DoctorLensAvailability::class);
        $sources = collect($service->sources());
        if ($sources->isEmpty()) { $this->lensAvailability = []; return; }
        if (! $sources->contains('id', $this->lensCheckSource)) $this->lensCheckSource = (string) $sources->first()['id'];
        $key = $this->lensAvailabilityKey();
        if (! $again && $key === $this->lensAvailabilityFor && $this->lensAvailability) return;

        $this->lensAvailability = $service->check($this->lensCheckSource, \App\Services\Optical\InHouseLensService::rx($this->state), (string) ($this->state['lensType'] ?? ''))
            + ['checked_at' => now()->format('H:i')];
        $this->lensAvailabilityFor = $key;
    }

    public function updatedLensCheckSource(): void
    {
        $this->checkLensAvailability(true);
    }

    public function selectLensProduct($productId)
    {
        // The refraction picks one lens: choosing another swaps the earlier pick instead of adding a second line.
        $previousId = $this->refractionLensProductId;
        if ($previousId && (string) $previousId === (string) $productId) {
            return;
        }
        if ($productId && \App\Support\Clinical\PrescribingRules::deskPricesLenses()) {
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'The front desk chooses the lens and its price with the patient. Name the lens type only.']);
            return;
        }

        $product = $productId ? Product::find($productId) : null;
        if ($productId && !$product) {
            return;
        }

        if ($previousId) {
            $this->releaseRefractionLens($previousId);
        }
        $this->refractionLensProductId = null;

        if (!$product) {
            $this->dispatch('notify', ...['type' => 'info', 'message' => 'Lens product removed from prescription list.']);
            return;
        }

        $countBefore = $this->refractionLensQuantity($product->id);
        $this->selectProduct($product->id);
        if ($this->refractionLensQuantity($product->id) > $countBefore) {
            $this->refractionLensProductId = $product->id;
            $this->dispatch('notify', ...['type' => 'success', 'message' => $previousId
                ? 'Lens product changed in prescription list.'
                : 'Lens product added to prescription list.']);
        }
    }

    /**
     * Reopening a saved refraction: its lens is the one unpaid lens line already on the visit, so
     * picking the same lens adds nothing and picking another replaces it (instead of billing two).
     */
    private function adoptSavedRefractionLens(): void
    {
        if ($this->refractionLensProductId || !($this->state['dispensing_required'] ?? false)) {
            return;
        }
        $lensIds = collect($this->lensProducts)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $saved = collect($this->productsList)->filter(fn ($item) => isset($item['cart_id'])
            && !$this->isLockedPrescriptionItem($item) && in_array((string) $item['product_id'], $lensIds, true));
        if ($saved->count() === 1) {
            $this->refractionLensProductId = $saved->first()['product_id'];
        }
    }

    /**
     * Saves the refraction's lens line to this visit's prescription (cart) if it is only on screen.
     * Returns true when a line was stored. Other unsaved prescription lines are left for the doctor.
     */
    private function storeRefractionLensLine(): bool
    {
        $productId = $this->refractionLensProductId;
        if (!$productId || !$this->consultationID) {
            return false;
        }

        // A lens swapped for this one: its saved line goes, unless the cashier already took payment.
        if ($this->releasedLensCartIds) {
            Cart::where('consultation_id', $this->consultationID)->whereIn('id', $this->releasedLensCartIds)
                ->where('is_dispensed', false)->where('purchased', false)->delete();
            $this->releasedLensCartIds = [];
        }

        foreach ($this->productsList as $index => $item) {
            if ($item['product_id'] != $productId || isset($item['cart_id']) || $this->isLockedPrescriptionItem($item)) {
                continue;
            }
            $cart = Cart::create([
                'patient_id' => $this->clearance->patient_id,
                'dispensed_by' => Auth::id(),
                'consultation_id' => $this->consultationID,
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'price' => $item['price'],
                'total' => $item['total'],
                'status' => 'pending',
                'is_dispensed' => false,
                'purchased' => false,
            ]);
            $this->productsList[$index]['cart_id'] = $cart->id;

            return true;
        }

        return false;
    }

    /** Takes one unit of the earlier refraction lens off its open (unsold) line, removing the line at zero. */
    private function releaseRefractionLens($productId): void
    {
        foreach ($this->productsList as $index => $item) {
            if ($item['product_id'] != $productId || $this->isLockedPrescriptionItem($item)) {
                continue;
            }
            $quantity = (int) $item['quantity'] - 1;
            if ($quantity < 1) {
                if (isset($item['cart_id'])) $this->releasedLensCartIds[] = (int) $item['cart_id'];
                unset($this->productsList[$index]);
                $this->productsList = array_values($this->productsList);
            } else {
                $this->productsList[$index]['quantity'] = $quantity;
                $this->productsList[$index]['total'] = $quantity * $item['price'];
            }
            return;
        }
    }

    private function refractionLensQuantity($productId): int
    {
        return (int) collect($this->productsList)
            ->filter(fn ($item) => $item['product_id'] == $productId && !$this->isLockedPrescriptionItem($item))
            ->sum('quantity');
    }
    
    public function render()
    {
        if ($this->activeTab === 'refraction') $this->signRefractionPowers();
        $profileQueries = (bool) config('performance.patient_records_profile');
        $profileStartedAt = hrtime(true);
        if ($profileQueries) {
            DB::flushQueryLog();
            DB::enableQueryLog();
        }
        $historyClassic = $this->activeTab === 'history' && $this->historyClassic();
        $patientRecords = $this->activeTab === 'history'
            ? Consultations::chart($this->clearance->patient_id)
                ->with(['diagnoses:id,name', 'user:id,name', 'refraction.lensOrder', 'branch:id,name'])
                ->when(! $historyClassic && $this->historyFilter !== '', function ($query) {
                    match ($this->historyFilter) {
                        'glaucoma' => $query->whereHas('diagnoses', fn ($d) => $d->where('name', 'like', '%glaucoma%')),
                        'high_iop' => $query->where(fn ($q) => $q->where('IOPOD', '>', 21)->orWhere('IOPOS', '>', 21)),
                        'rx' => $query->whereHas('refraction'),
                        'hide_empty' => $query->where(fn ($q) => $q->whereHas('diagnoses')->orWhereNotNull('IOPOD')->orWhereNotNull('IOPOS')
                            ->orWhere(fn ($c) => $c->whereNotNull('chiefComplaint')->where('chiefComplaint', '!=', '')->where('chiefComplaint', 'not like', 'Not recorded%'))),
                        default => null,
                    };
                })
                ->when($this->searchTerm, fn($query) =>
                    $query->where(function ($searchQuery) {
                        $searchQuery->where('chiefComplaint', 'like', "%{$this->searchTerm}%")
                            ->orWhere('notes', 'like', "%{$this->searchTerm}%");
                    })
                )
                ->orderByDesc('created_at')
                ->paginate(10)
            : collect();

        $searchResults = collect($this->searchResults);

        $historyRefractions = $this->activeTab === 'history'
            ? Refractions::chart($this->patient->id)->with(['user:id,name', 'consultation:id,created_at', 'lensOrder'])
                ->where('created_at', '>=', now()->subYears(3))->latest()->limit(30)->get()
            : collect();
        $historyDocuments = $this->activeTab === 'history'
            ? PatientDocument::withoutGlobalScope('branch')->with('uploadedBy:id,name')->where('patient_id', $this->patient->id)->latest()->limit(12)->get()
            : collect();
        // Scan orders from the Scan Desk, with their result files: a scan marked done shows even without a file.
        $patientScanOrders = in_array($this->activeTab, ['history', 'bills'], true) && LicenseService::has(Feature::DIAGNOSTIC_SCANS)
            ? \App\Models\ScanOrder::withoutGlobalScope('branch')->where('patient_id', $this->patient->id)->where('status', '!=', 'cancelled')
                ->with(['items:id,scan_order_id,scan_name,eye', 'orderedBy:id,name', 'partner:id,name',
                    'documents' => fn ($q) => $q->withoutGlobalScope('branch')])
                ->latest()->limit(12)->get()
            : collect();
        $scanTabCount = $this->activeTab === 'history'
            ? $patientScanOrders->count() + PatientDocument::withoutGlobalScope('branch')->where('patient_id', $this->patient->id)->whereNull('scan_order_id')->count()
            : $this->patientDocumentCount;
        $previousMedications = $this->activeTab === 'prescription' ? $this->previousMedications : collect();
        $legacyPayments = $this->activeTab === 'history' && $this->legacyPaymentCount
            ? \App\Models\PatientLegacyPayment::where('patient_id', $this->patient->id)->orderByDesc('paid_at')->get()
            : collect();
        $latestHistoryVisit = $this->activeTab === 'history'
            ? Consultations::chart($this->patient->id)->with(['diagnoses:id,name', 'user:id,name', 'branch:id,name'])->latest()->first()
            : null;
        // Redesigned Previous Visits: the last visit's prescribed items and the visit before it (for the IOP change),
        // and what each visit on this page prescribed.
        $historyRedesign = $this->activeTab === 'history' && ! $historyClassic;
        $lastVisitItems = [];
        $visitItems = [];
        $previousIopVisit = null;
        if ($historyRedesign) {
            $pageIds = $patientRecords->pluck('id')->map(fn ($id) => (int) $id)->all();
            $visitItems = $this->historyVisitItems(array_values(array_unique(array_merge($pageIds, $latestHistoryVisit ? [(int) $latestHistoryVisit->id] : []))));
            $lastVisitItems = $latestHistoryVisit ? ($visitItems[$latestHistoryVisit->id] ?? []) : [];
            $previousIopVisit = $latestHistoryVisit
                ? Consultations::chart($this->patient->id)->where('id', '!=', $latestHistoryVisit->id)
                    ->where('created_at', '<=', $latestHistoryVisit->created_at)
                    ->where(fn ($q) => $q->whereNotNull('IOPOD')->orWhereNotNull('IOPOS'))
                    ->latest()->first(['id', 'IOPOD', 'IOPOS', 'created_at'])
                : null;
        }

        // The visits a document can be filed under (the visit list above is only loaded on History).
        $documentVisits = $this->activeTab === 'bills'
            ? Consultations::chart($this->patient->id)->latest()->limit(30)->get(['id', 'created_at'])
            : collect();
        $patientDocuments = $this->activeTab === 'bills'
            ? PatientDocument::with(['uploadedBy:id,name', 'consultation:id,created_at'])
                ->where('patient_id', $this->patient->id)
                ->latest()
                ->paginate(15, ['*'], 'documentsPage')
            : collect();

        $auditTrails = $this->activeTab === 'history'
            ? AuditTrail::with('user:id,name')->where('patient_id', $this->patient->id)->latest()->limit($this->auditLimit)->get()
            : collect();

        $folderClassic = $this->folderClassic();
        $folderFacts = $folderClassic ? [] : $this->folderFacts();

        $upcomingAppointment = (! $folderClassic || in_array($this->activeTab, ['prescription', 'history'], true))
            ? Appointments::where('patient_id', $this->patient->id)
                ->where('scheduled_at', '>=', now())
                ->whereNotIn('status', ['Seen', 'Missed', 'Done', 'Cancelled', 'Canceled'])
                ->orderBy('scheduled_at')->first()
            : null;

        // Plan tier parts of the record: charts and risk flags, the PDFs, clinical documents.
        $canCharts = LicenseService::has(Feature::HISTORY_CHARTS);
        $canClinicalPdfs = LicenseService::has(Feature::CLINICAL_PDFS);
        $canDocuments = LicenseService::has(Feature::CLINICAL_DOCUMENTS);
        $canAppointments = LicenseService::has(Feature::APPOINTMENTS);
        $canReferrals = LicenseService::has(Feature::REFERRALS);
        // Latest vitals (BP, sugar, IOP) for this patient, shown in the consultation and history.
        $canVitals = LicenseService::has(Feature::VITALS);
        $latestVitals = $canVitals && in_array($this->activeTab, ['consultation', 'history'], true)
            ? \App\Models\Vital::with('recorder:id,name')->where('patient_id', $this->patient->id)->latest('recorded_at')->latest('id')->first()
            : null;
        $clinicalTrendData = $this->activeTab === 'history' && $canCharts ? $this->clinicalTrendData : [];
        $eyeDiseaseRiskFlags = $this->activeTab === 'history' && $canCharts ? $this->eyeDiseaseRiskFlags : [];
        $lensOptions = collect();
        if ($this->activeTab === 'refraction') {
            $cachedLensOptions = Cache::remember(\App\Support\Tenancy\TenantCache::key('patient-records:lens-options:v2'), now()->addHour(), fn () =>
                LensOption::query()->select(['id', 'family', 'display_name'])
                    ->orderByRaw("CASE family WHEN 'Single Vision' THEN 1 WHEN 'Bifocal' THEN 2 WHEN 'Progressive' THEN 3 ELSE 4 END")
                    ->orderBy('display_name')->get()->groupBy('family')
                    ->map(fn ($options) => $options->map(fn ($option) => $option->only(['id', 'family', 'display_name']))->all())
                    ->all()
            );
            $lensOptions = collect($cachedLensOptions)->map(fn ($options) =>
                collect($options)->map(fn ($option) => (object) $option)
            );
        }

        if ($profileQueries) {
            $queries = DB::getQueryLog();
            $queryMs = round(collect($queries)->sum('time'), 2);
            $dataLoadMs = round((hrtime(true) - $profileStartedAt) / 1_000_000, 2);
            $level = $dataLoadMs >= config('performance.patient_records_slow_ms') ? 'warning' : 'info';
            Log::channel(config('performance.patient_records_log_channel'))->{$level}('Patient records tab profile', [
                'patient_id' => $this->patient->id,
                'clearance_id' => $this->clearance->id,
                'tab' => $this->activeTab,
                'query_count' => count($queries),
                'query_ms' => $queryMs,
                'data_load_ms' => $dataLoadMs,
                'slowest_queries' => collect($queries)->sortByDesc('time')->take(5)->map(fn ($query) => [
                    'time_ms' => $query['time'],
                    'sql' => $query['query'],
                ])->values()->all(),
            ]);
            DB::disableQueryLog();
        }

        return view('livewire.doctor.patient-records-component', compact('patientRecords', 'documentVisits', 'searchResults', 'clinicalTrendData', 'eyeDiseaseRiskFlags', 'patientDocuments', 'auditTrails', 'upcomingAppointment', 'lensOptions', 'historyRefractions', 'historyDocuments', 'patientScanOrders', 'scanTabCount', 'latestHistoryVisit', 'legacyPayments', 'previousMedications', 'historyClassic', 'lastVisitItems', 'visitItems', 'previousIopVisit', 'canCharts', 'canClinicalPdfs', 'canDocuments', 'canAppointments', 'canReferrals', 'canVitals', 'latestVitals', 'folderClassic', 'folderFacts'))
            ->layout('layouts.clinic', ['menu' => 'doctor']);
    }
}
