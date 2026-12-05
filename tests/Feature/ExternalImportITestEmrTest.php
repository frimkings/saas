<?php

namespace Tests\Feature;

use App\Livewire\Platform\ExternalImportComponent;
use App\Models\{Clinic, ExternalImportBatch, Patient, User};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;
use ZipArchive;

/**
 * Legacy Imports → From other software → iTestEMR, with made-up records shaped like a capture of
 * iTestEMR's pages: the Patient's Directory as .csv, the Print All Records pages in one .html, stock lists as .csv.
 */
class ExternalImportITestEmrTest extends TestCase
{
    use GivesClinicsAccess, RefreshDatabase;

    private User $admin;
    private User $owner;
    private User $doctor;
    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->create();
        $this->admin->forceFill(['is_platform_admin' => true])->save();
        $this->clinic = $this->activeClinic(['name' => 'Hope Eyes', 'slug' => 'hope-eyes']);
        $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->owner = User::factory()->create(['name' => 'Owner Person', 'email' => 'owner@hope.test']);
        $this->doctor = User::factory()->create(['name' => 'Dr. Isaac Poku', 'email' => 'isaac@hope.test']);
        $this->clinic->users()->attach($this->owner->id, ['status' => 'active', 'is_default' => true, 'clinic_role' => 'Super Admin']);
        $this->clinic->users()->attach($this->doctor->id, ['status' => 'active', 'is_default' => true, 'clinic_role' => 'Doctor']);
        DB::table('diagnoses')->insert(['clinic_id' => $this->clinic->id, 'name' => 'Presbyopia', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function csv(array $headers, array $rows): string
    {
        $q = fn ($v) => preg_match('/[",\r\n]/', (string) $v) ? '"'.str_replace('"', '""', $v).'"' : (string) $v;

        return "\u{FEFF}".implode("\r\n", array_map(fn ($r) => implode(',', array_map($q, $r)), [$headers, ...array_map(fn ($r) => array_map(fn ($h) => $r[$h] ?? '', $headers), $rows)]));
    }

    private function patientsCsv(): string
    {
        $headers = ['Patients ID', 'Name', 'Sex', 'DOB', 'Age', 'Contact', 'Address', 'E-mail', 'Occupation', 'Company', 'Next of Kin', 'Next of Kin Contact', 'Insurance Scheme', 'Insurance#', 'Staff ID', 'Patient Type', 'SMS Alert', 'First Visit', 'Branch', 'Photo', 'internal_id'];

        return $this->csv($headers, [
            ['Patients ID' => 'KAS/0002/26', 'Name' => 'Ama Serwaa', 'Sex' => 'Female', 'DOB' => '15 May 1960', 'Contact' => '0240000001', 'Address' => 'Kasoa', 'Occupation' => 'Trader', 'Next of Kin' => 'Kofi', 'Next of Kin Contact' => '0240000009', 'First Visit' => '05-Mar-2026', 'internal_id' => '3'],
            ['Patients ID' => 'KAS/0001/26', 'Name' => 'Yaw Boateng', 'Sex' => 'Male', 'DOB' => '', 'Contact' => '0240000002', 'First Visit' => '01-Mar-2026', 'internal_id' => '2'],
        ]);
    }

    /** One folder per patient, as the capture saves them: cover table, then the sections of each visit. */
    private function recordsHtml(): string
    {
        $future = now()->addMonths(6)->toDateString();
        $visit = fn (int $n, string $date, string $time, string $id, string $body) => '<div class="page-break"></div><!-- VISIT HEADER --><div class="section"><div class="section-title text-danger fw-medium"> Visit #'.$n.' – '.$date.' </div>'
            .'<table class="table-clinic"><tbody><tr><th>Doctor</th><td>Dr. Isaac Asare Poku</td><th>Visit ID</th><td>'.$id.'</td></tr><tr><th>Visit Time</th><td>'.$date.' '.$time.'</td><th>Total Visits</th><td></td></tr></tbody></table></div>'.$body;
        $cover = fn (string $name, string $no) => '<div class="cover-page"><div class="cover-patient-title"> Patient Folder </div><table class="cover-table"><tbody><tr><td><strong>Patient Name:</strong></td><td>'.$name.'</td></tr><tr><td><strong>Patient ID:</strong></td><td>'.$no.'</td></tr></tbody></table></div>';
        $treatment = fn (array $dx, array $meds) => '<div class="section"><div class="section-title">Diagnosis &amp; Treatment</div><p class="label">Diagnosis:</p>'.implode('', array_map(fn ($d, $i) => '<p>'.($i + 1).'. '.$d.'</p>', $dx, array_keys($dx)))
            .'<p class="label">Medication:</p>'.implode('', array_map(fn ($m, $i) => '<p>'.($i + 1).'. '.$m.'</p>', $meds, array_keys($meds))).'</div>'
            .'<div class="section"><div class="section-title">External Medication</div><strong>External Medication:</strong><ol></ol><p><strong>Additional Treatment Plan:</strong></p><p>-</p></div>';
        $review = fn (string $period, string $next) => '<div class="section"><div class="section-title">Review &amp; Follow-Up</div><table style="width:100%"><tbody><tr><td><strong>Review Period:</strong> '.$period.'</td><td><strong>Next Visit:</strong> '.$next.' 00:00:00</td><td><strong>Time:</strong> 10:30:00</td></tr><tr><td colspan="3"><strong>Consultation Status:</strong></td></tr></tbody></table></div>';

        $ama = $cover('Ama Serwaa', 'KAS/0002/26')
            .$visit(1, '2026-03-05', '10:15:00', '501',
                '<div class="section"><div class="section-title">Vision &amp; Vitals</div><table class="table-clinic"><thead><tr><th></th><th>OD</th><th>OS</th><th>OU</th></tr></thead><tbody>'
                .'<tr><th>Unaided VA</th><td>6/9</td><td>6/12-2</td><td></td></tr><tr><th>Pinhole</th><td>6/6</td><td></td><td>-</td></tr><tr><th>IOP (mmHg)</th><td>17</td><td>15</td><td>-</td></tr></tbody></table>'
                .'<div class="vitals-grid"><div class="vital-box"><strong>Pulse</strong><br> 72 bpm </div><div class="vital-box"><strong>Blood Pressure</strong><br> 130/85 </div><div class="vital-box"><strong>Temperature</strong><br> - °C </div><div class="vital-box"><strong>Weight</strong><br> - kg </div></div></div>'
                .'<div class="section"><div class="section-title">History</div><p><span class="label">Presenting Complaint:</span> Blurred near vision</p><p><span class="label">Hx of Complaint:</span></p><p><span class="label">Medical History:</span> Hypertension</p><p><span class="label">Drug History:</span> None</p></div>'
                .'<div class="section"><div class="section-title"> Refraction <span style="font-size:11px"> – By Dr. Isaac Asare Poku </span></div><table style="width:100%"><thead><tr><th>Eye</th><th>Sphere</th><th>Cylinder</th><th>Axis</th><th>VA</th></tr></thead><tbody>'
                .'<tr><td><strong>OD</strong></td><td>+0.50</td><td>-0.75</td><td>90</td><td>6/6</td></tr><tr><td><strong>OS</strong></td><td>+0.75</td><td></td><td></td><td>6/6</td></tr></tbody></table>'
                .'<p><strong>Add:</strong> OD + 1.50 | OS + 1.50 </p><p><strong>PD:</strong> 63</p><p><strong>Auto-Refraction:</strong></p><pre style="background:#f8f8f8">OD = +0.75/-1.00x88 OS = No data</pre></div>'
                .$treatment(['Presbyopia (BE)', 'Dry Eyes (BE)'], ['Oculose – 30', 'Visomox – 1 drop four times a day for one week'])
                .'<div class="section"><div class="section-title">Spectacle Prescription</div><table style="width:100%"><tbody><tr><th>Eye</th><th>Sphere</th><th>Cyl</th><th>Axis</th><th>VA</th></tr>'
                .'<tr><td><strong>OD</strong></td><td>+0.50</td><td>-0.75</td><td>90</td><td>6/6</td></tr><tr><td><strong>OS</strong></td><td>+0.75</td><td></td><td></td><td>6/6</td></tr></tbody></table><p><strong>ADD:</strong> OD +1.50 | OS +1.50 </p><p><strong>PD:</strong> 63</p></div>'
                .$review('1 year', '2027-03-05'))
            .$visit(2, now()->subDay()->toDateString(), '09:00:00', '640', $treatment(['Bacterial Conjunctivitis (RE)'], []).'<div class="section"><div class="section-title">Spectacle Prescription</div></div>'.$review('6 months', $future));
        $yaw = $cover('Yaw Boateng', 'KAS/0001/26')
            .$visit(1, '2026-03-01', '08:30:00', '400', $treatment(['Normal Eyes (BE)'], []).'<div class="section"><div class="section-title">Spectacle Prescription</div><table style="width:100%"><tbody><tr><th>Eye</th><th>Sphere</th><th>Cyl</th><th>Axis</th><th>VA</th></tr>'
                .'<tr><td><strong>OD</strong></td><td>-2.00</td><td></td><td></td><td>6/6</td></tr><tr><td><strong>OS</strong></td><td>-2.25</td><td></td><td></td><td>6/6</td></tr></tbody></table><p><strong>ADD:</strong> OD | OS </p><p><strong>PD:</strong> 61</p></div>'.$review('1 week', '2026-03-08'))
            .$visit(2, '2026-03-01', '11:00:00', '401', $treatment(['Myopia (BE)'], ['Oculose – 30']).'<div class="section"><div class="section-title">Spectacle Prescription</div></div>');
        $stranger = $cover('Not In Directory', 'KAS/0099/26').$visit(1, '2026-03-02', '08:00:00', '1', $treatment(['Myopia (BE)'], []));

        return '<!doctype html><html><head><meta charset="utf-8"></head><body>'
            .'<section class="px" id="p3">'.$ama.'</section><section class="px" id="p2">'.$yaw.'</section><section class="px" id="p100">'.$stranger.'</section></body></html>';
    }

    private function uploads(bool $withPatients = true): array
    {
        $files = [
            UploadedFile::fake()->createWithContent('eyes-of-hope-patient-records.html', $this->recordsHtml()),
            UploadedFile::fake()->createWithContent('eyes-of-hope-frames.csv', $this->csv(['#', 'Frame Code', 'Cost', 'Price Low', 'Price High', 'Bought', 'Sold', 'Left', 'Broken', 'Remarks', 'Created'], [
                ['#' => '4', 'Frame Code' => 'Anti Eye Strain Frame', 'Cost' => '33.00', 'Price Low' => '250.00', 'Price High' => '270.00', 'Left' => '3', 'Created' => '20 Feb 2026'],
                ['#' => '1', 'Frame Code' => '', 'Cost' => '0.00', 'Left' => '2', 'Created' => '19 Feb 2026'],
            ])),
            UploadedFile::fake()->createWithContent('eyes-of-hope-drugs.csv', $this->csv(['#', 'Drug Name', 'Bought', 'Sold', 'Left', 'Type', 'Route'], [['#' => '15', 'Drug Name' => 'Latmo', 'Bought' => '117', 'Sold' => '68', 'Left' => '49', 'Type' => 'AntiGlaucoma', 'Route' => 'Eye']])),
            UploadedFile::fake()->createWithContent('eyes-of-hope-lens-prices.csv', $this->csv(['LensID', 'Index', 'CL', 'Lens Type', 'Reflectivity', 'Coating', 'Sph Range', 'Cyl Range', 'Add Range', 'Cost', 'Sell', 'Lens Stocked', 'Lens Sold'], [
                ['LensID' => '6', 'Index' => '1.56', 'Lens Type' => 'Photochromic single V', 'Reflectivity' => 'Anti Reflective', 'Coating' => 'PhotoChromic', 'Sph Range' => '0.00 to -6.00', 'Cyl Range' => '0.00 to-2.00', 'Add Range' => '0', 'Cost' => '60.00', 'Sell' => '250.00'],
            ])),
            UploadedFile::fake()->createWithContent('eyes-of-hope-staff.csv', $this->csv(['Name', 'Branch', 'Contact', 'Email', 'Registered', 'Role', 'Department', 'Next of Kin', 'Next of Kin Contact', 'Staff ID', 'State'], [['Name' => 'Someone', 'Role' => 'Clinician', 'Registered' => '2026-02-12', 'Staff ID' => '3']])),
            UploadedFile::fake()->createWithContent('notes.csv', "a,b\n1,2"),
        ];
        if ($withPatients) $files[] = UploadedFile::fake()->createWithContent('eyes-of-hope-patients.csv', $this->patientsCsv());

        return $files;
    }

    /** What an administrator login adds to the capture: payments, balances, spectacle orders and price lists. */
    private function financeUploads(): array
    {
        return [
            UploadedFile::fake()->createWithContent('payments.csv', $this->csv(['Date', 'No', 'Patient', 'Mode', 'Amount', 'Taken By'], [
                ['Date' => '2026-03-05', 'No' => '7', 'Patient' => 'Ama  Serwaa', 'Mode' => 'Mobile Money', 'Amount' => '350.00', 'Taken By' => 'Miracle Collins'],
                ['Date' => '2026-03-01', 'No' => '8', 'Patient' => 'Yaw Boateng', 'Mode' => 'Cash', 'Amount' => '80.00', 'Taken By' => 'Miracle Collins'],
                ['Date' => '2026-03-02', 'No' => '9', 'Patient' => 'Someone Unknown', 'Mode' => 'Cash', 'Amount' => '20.00', 'Taken By' => 'Miracle Collins'],
            ])),
            UploadedFile::fake()->createWithContent('outstanding-balances.csv', $this->csv(['Date', 'Invoice', 'Patient ID', 'Patient', 'Contact', 'Item', 'Net TopUp', 'Amount Paid', 'Balance'], [
                ['Date' => '05 Mar, 2026', 'Invoice' => '170', 'Patient ID' => 'KAS/0002/26', 'Patient' => 'Ama Serwaa', 'Item' => 'Lens', 'Net TopUp' => '₵480.00', 'Amount Paid' => '₵250.00', 'Balance' => '₵230.00'],
                ['Date' => '01 Mar, 2026', 'Invoice' => '171', 'Patient ID' => 'KAS/0001/26', 'Patient' => 'Yaw Boateng', 'Item' => 'Frame', 'Net TopUp' => '₵300.00', 'Amount Paid' => '₵300.00', 'Balance' => '₵0.00'],
            ])),
            UploadedFile::fake()->createWithContent('spectacle-orders.csv', $this->csv(['Order ID', 'Date', 'Patient ID', 'Patient', 'Contact', 'RE Rx', 'LE Rx', 'Lens', 'Add OD', 'Add OS', 'PD', 'Frame', 'Frame Price', 'Lens Price', 'Total', 'Ordered', 'Orders In', 'Received', 'Remarks', 'Staff'], [
                ['Order ID' => '366', 'Date' => '2026-03-05', 'Patient ID' => 'KAS/0002/26', 'Patient' => 'Ama Serwaa', 'RE Rx' => '+0.50 / -0.75 X 90 6/6', 'LE Rx' => '+0.75 / X 6/6', 'Lens' => 'PHOTOCHROMIC PROGRESSIVE', 'PD' => '63', 'Frame' => 'EOH FF247', 'Frame Price' => '250.00', 'Lens Price' => '800.00', 'Total' => '1050.00', 'Remarks' => 'N/A', 'Staff' => 'Mensah Ruth'],
            ])),
            UploadedFile::fake()->createWithContent('service-prices.csv', $this->csv(['Product ID', 'Branch', 'Product/Service', 'Price', 'Type', 'Comment'], [
                ['Product ID' => '5', 'Product/Service' => 'Cycloplegic Refraction', 'Price' => '30.00', 'Type' => 'Service'],
                ['Product ID' => '1', 'Product/Service' => 'Registration', 'Price' => '50.00', 'Type' => 'Registration'],
            ])),
            UploadedFile::fake()->createWithContent('drug-prices.csv', $this->csv(['ID', 'Drug Name', 'Quantity Bought', 'Quantity Sold', 'Quantity Left', 'Unit Price (₵)', 'Selling Price (₵)', 'Unit Profit (₵)', 'Drug Type', 'Drug Route'], [
                ['ID' => '15', 'Drug Name' => 'Latmo', 'Quantity Bought' => '117', 'Unit Price (₵)' => '45.00', 'Selling Price (₵)' => '90.00', 'Drug Type' => 'AntiGlaucoma', 'Drug Route' => 'Eye'],
            ])),
        ];
    }

    private function checked(?array $files = null)
    {
        return Livewire::actingAs($this->admin)->test(ExternalImportComponent::class)
            ->set('clinicId', $this->clinic->id)->set('source', 'itestemr')->set('sheetFiles', $files ?? $this->uploads())->call('checkFiles')->assertHasNoErrors();
    }

    private function imported()
    {
        return $this->checked()->set('staff.'.md5('name:dr. isaac asare poku'), (string) $this->doctor->id)
            ->set('confirmation', 'IMPORT hope-eyes')->call('startImport')->assertHasNoErrors();
    }

    public function test_checking_the_capture_recognises_each_file_and_writes_nothing(): void
    {
        $this->checked()->assertSee('iTestEMR')->assertSee('Dr. Isaac Asare Poku')->assertSee('notes.csv')->assertSee('next-of-kin field');

        $batch = ExternalImportBatch::sole();
        $a = $batch->analysis;
        $this->assertSame('itestemr', $batch->source);
        $this->assertSame([], $a['errors']);
        $this->assertSame(2, $a['patients']['total']);
        $this->assertSame(1, $a['patients']['no_dob']);
        $this->assertSame(1, $a['patients']['next_of_kin']);
        $this->assertSame([], $a['patients']['no_folder']);
        $this->assertSame(3, $a['visits'], 'the folder of a patient missing from the directory is not counted; Yaw\'s two visits on one day count once');
        $this->assertSame(1, $a['same_day_visits']);
        $this->assertSame(['records' => 1], $a['orphans']);
        $this->assertSame(1, $a['future_appointments'], 'only Ama\'s latest review is still ahead');
        $this->assertSame(4, $a['items']['count']);
        $this->assertSame(4, $a['new_diagnoses'], 'Presbyopia exists; Dry Eyes, Bacterial Conjunctivitis, Normal Eyes and Myopia are new');
        $this->assertSame(['notes.csv'], $a['unknown_files']);
        $this->assertSame('eyes-of-hope-staff.csv', $a['sheets']['staff']['file']);
        $this->assertSame(['name:dr. isaac asare poku'], array_column($a['staff'], 'key'));
        $this->assertSame(0, Patient::withoutGlobalScopes()->where('clinic_id', $this->clinic->id)->count());
    }

    public function test_choosing_itestemr_shows_the_capture_button_and_its_steps(): void
    {
        $page = Livewire::actingAs($this->admin)->test(ExternalImportComponent::class);
        $page->assertDontSee('Nexus · iTestEMR capture');

        $page->set('source', 'itestemr')->assertSee('Getting the files out of iTestEMR')->assertSee('Nexus · iTestEMR capture')->assertSee('Copy the script');
        $script = file_get_contents(resource_path('tools/itestemr-capture.js'));
        $this->assertStringContainsString('href="javascript:'.e(rawurlencode($script)).'"', $page->html(), 'the bookmark button carries the whole capture script');
        foreach (['patients.csv', 'patient-records.html', 'hms-print-all-patient-folder', 'capture-report.txt'] as $part) $this->assertStringContainsString($part, $script);
    }

    public function test_the_patients_file_is_required_and_other_kinds_of_file_are_refused(): void
    {
        $this->checked($this->uploads(false))->assertSee('Directory file (patients.csv) is needed')->assertDontSee('Import into Hope Eyes');

        Livewire::actingAs($this->admin)->test(ExternalImportComponent::class)->set('clinicId', $this->clinic->id)->set('source', 'itestemr')
            ->set('sheetFiles', [UploadedFile::fake()->createWithContent('x.xlsx', 'x')])->call('checkFiles')->assertHasErrors('sheetFiles');
    }

    public function test_importing_brings_in_patients_visits_refractions_and_products(): void
    {
        $this->imported();
        $batch = ExternalImportBatch::sole();
        $this->assertSame('completed', $batch->status, (string) $batch->error);
        $this->assertSame([], Storage::disk('local')->allFiles('external-imports'));

        $ama = DB::table('patients')->where('clinic_id', $this->clinic->id)->where('pxnumber', 'KAS/0002/26')->first();
        $this->assertSame(['Ama Serwaa', '1960-05-15', 'Female', '0240000001', 'Kasoa', 'Trader'], [$ama->name, $ama->dob, $ama->gender, $ama->contact, $ama->address, $ama->occupation]);
        $this->assertSame('2026-03-05', substr($ama->created_at, 0, 10));
        $this->assertSame(['KAS/0001/26', 'KAS/0002/26'], DB::table('patients')->orderBy('pxnumber')->pluck('pxnumber')->all());

        $first = DB::table('consultations')->where('patient_id', $ama->id)->orderBy('created_at')->first();
        $this->assertSame('2026-03-05 10:15:00', $first->created_at);
        $this->assertSame('Blurred near vision', $first->chiefComplaint);
        $this->assertSame("Medical history: Hypertension\nDrug history: None", $first->others);
        $this->assertSame(['6/9', '6/12-2'], [$first->vaOD6m, $first->vaOS6m]);
        $this->assertEquals([17, 15], [$first->IOPOD, $first->IOPOS]);
        $this->assertSame($this->doctor->id, (int) $first->user_id);
        foreach (['Vitals: Pulse 72 bpm · Blood Pressure 130/85', 'Pinhole VA: OD 6/6', 'Diagnosis: Presbyopia (BE); Dry Eyes (BE)', '- Oculose – 30', 'Review in 1 year (next visit 05 Mar 2027).', 'Imported from Previous Software (visit 501).'] as $line)
            $this->assertStringContainsString($line, $first->notes);
        $this->assertStringNotContainsString('Temperature', $first->notes, 'blank vitals stay out');
        $this->assertDatabaseHas('cashier_patient_clearances', ['id' => $first->clearance_id, 'payment_status' => 'Paid', 'doctor_status' => 1, 'clearance_date' => '2026-03-05']);

        $dx = DB::table('consultation_diagnosis')->join('diagnoses', 'diagnoses.id', '=', 'diagnosis_id')->where('consultation_id', $first->id)->orderBy('name')->pluck('name')->all();
        $this->assertSame(['Dry Eyes', 'Presbyopia'], $dx);
        $meds = DB::table('patient_legacy_medications')->where('consultation_id', $first->id)->orderBy('item')->get();
        $this->assertSame([['Oculose', '30', null], ['Visomox', null, '1 drop four times a day for one week']], $meds->map(fn ($m) => [$m->item, $m->quantity, $m->note])->all());
        $this->assertSame(['itestemr'], $meds->pluck('source')->unique()->values()->all());

        $rx = DB::table('refractions')->where('consultation_id', $first->id)->sole();
        $this->assertEquals([0.5, -0.75, 90, 1.5, '6/6'], [$rx->subjective_od_sphere, $rx->subjective_od_cylinder, $rx->subjective_od_axis, $rx->subjective_od_add, $rx->subjective_od_bcva]);
        $this->assertEquals([0.75, -1.0, 88], [$rx->objective_od_sphere, $rx->objective_od_cylinder, $rx->objective_od_axis]);
        $this->assertSame('auto_refraction', $rx->objective_method);
        $this->assertNull($rx->objective_os_sphere);
        $this->assertSame(['+1.50', '+1.50', 63], [$rx->refractionOD_ADD, $rx->refractionOS_ADD, (int) $rx->pd]);
        $this->assertNotNull($rx->refractionOD);

        $yaw = DB::table('patients')->where('pxnumber', 'KAS/0001/26')->first();
        $yawRx = DB::table('refractions')->join('consultations', 'consultations.id', '=', 'refractions.consultation_id')->where('consultations.patient_id', $yaw->id)->sole();
        $this->assertEquals([-2.0, -2.25, null], [$yawRx->subjective_od_sphere, $yawRx->subjective_os_sphere, $yawRx->objective_method], 'a spectacle prescription alone becomes the refraction');
        $yawVisit = DB::table('consultations')->where('patient_id', $yaw->id)->sole();
        $this->assertSame('2026-03-01 08:30:00', $yawVisit->created_at, 'two visits on one day become one consultation at the first time');
        $this->assertStringContainsString('Diagnosis: Normal Eyes (BE); Myopia (BE)', $yawVisit->notes);
        $this->assertStringContainsString('2 visits on this day', $yawVisit->notes);
        $this->assertStringContainsString('(visit 400, 401)', $yawVisit->notes);
        $this->assertSame(2, DB::table('consultation_diagnosis')->where('consultation_id', $yawVisit->id)->count());

        $this->assertSame(3, DB::table('consultations')->count());
        $this->assertSame(['records' => ['patient not in the directory file' => 1]], array_intersect_key($batch->result['skipped'], ['records' => 1]));

        $appointment = DB::table('appointments')->sole();
        $this->assertSame([$ama->id, 'Pending', 'Review', $this->doctor->id], [(int) $appointment->patient_id, $appointment->status, $appointment->title, (int) $appointment->doctor_id]);
        $this->assertSame(now()->addMonths(6)->toDateString().' 10:30:00', $appointment->scheduled_at);

        $products = DB::table('products')->join('categories', 'categories.id', '=', 'products.category_id')->orderBy('products.name')
            ->get(['products.name', 'products.quantity', 'products.cost_price', 'products.selling_price', 'products.batch_number', 'categories.type']);
        $this->assertSame([
            ['Anti Eye Strain Frame', 0, 33.0, 270.0, 'frame'],
            ['Latmo', 0, 0.0, 0.0, 'drug'],
            ['Photochromic single V 1.56 PhotoChromic Anti Reflective (Sph 0.00 to -6.00, Cyl 0.00 to-2.00)', 0, 60.0, 250.0, 'lens'],
        ], $products->map(fn ($p) => [$p->name, (int) $p->quantity, (float) $p->cost_price, (float) $p->selling_price, $p->type])->all());
        $this->assertTrue($products->every(fn ($p) => $p->batch_number === null), 'no made-up batch numbers');
        $this->assertSame(['frames' => ['no name' => 1]], array_intersect_key($batch->result['skipped'], ['frames' => 1]));
        $this->assertSame(0, DB::table('sales')->count());
    }

    public function test_an_administrator_capture_brings_payments_balances_spectacle_orders_and_prices(): void
    {
        $this->checked([...$this->uploads(), ...$this->financeUploads()]);
        $a = ExternalImportBatch::sole()->analysis;
        $this->assertSame([], $a['errors']);
        $this->assertEquals(['count' => 3, 'total' => 450, 'unmatched' => 1], $a['payments']);
        $this->assertEquals(['count' => 1, 'total' => 230, 'unknown_patients' => 0], $a['balances'], 'a fully paid invoice is not a balance');
        $this->assertSame(1, $a['spectacles']);

        Livewire::actingAs($this->admin)->test(ExternalImportComponent::class)->call('selectBatch', ExternalImportBatch::sole()->id)
            ->set('confirmation', 'IMPORT hope-eyes')->call('startImport')->assertHasNoErrors();
        $batch = ExternalImportBatch::sole();
        $this->assertSame('completed', $batch->status, (string) $batch->error);
        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->value('id');
        $yaw = DB::table('patients')->where('pxnumber', 'KAS/0001/26')->value('id');

        $payments = DB::table('patient_legacy_payments')->orderBy('paid_at')->get();
        $this->assertSame([[$yaw, 80.0, 'Cash'], [$ama, 350.0, 'Mobile Money']], $payments->map(fn ($p) => [(int) $p->patient_id, (float) $p->amount, $p->payment_method])->all(), 'matched by name, spaces ignored');
        $this->assertSame(['itestemr'], $payments->pluck('source')->unique()->values()->all());
        $this->assertSame(['payments' => ['name not found among the patients' => 1]], array_intersect_key($batch->result['skipped'], ['payments' => 1]));
        $this->assertSame(0, DB::table('payment_transactions')->count(), 'old payments stay out of the books');

        $sale = DB::table('sales')->sole();
        $this->assertSame([$ama, 'ITE-INV-170', 230.0, 0.0, 'partial', '2026-03-05'], [(int) $sale->patient_id, $sale->transaction_id, (float) $sale->total_amount, (float) $sale->amount_paid, $sale->payment_status, substr($sale->created_at, 0, 10)]);

        $notes = DB::table('consultations')->where('patient_id', $ama)->whereDate('created_at', '2026-03-05')->value('notes');
        $this->assertStringContainsString("Spectacle order 366 in the previous software, 05 Mar 2026:\nRx: RE +0.50 / -0.75 X 90 6/6; LE +0.75 / X 6/6; PD 63", $notes);
        $this->assertStringContainsString('Frame: EOH FF247 (GHS 250.00)', $notes);
        $this->assertStringContainsString('Total GHS 1,050.00 · recorded by Mensah Ruth', $notes);

        $latmo = DB::table('products')->where('name', 'Latmo')->sole();
        $this->assertEquals([45, 90], [$latmo->cost_price, $latmo->selling_price], 'the administrator\'s drug prices replace the priceless drug list');
        $services = DB::table('products')->join('categories', 'categories.id', '=', 'category_id')->where('categories.type', 'service')->orderBy('products.name')->pluck('selling_price', 'products.name')->map(fn ($p) => (float) $p)->all();
        $this->assertSame(['Cycloplegic Refraction' => 30.0, 'Registration' => 50.0], $services);
        // Services are never counted, so the POS can sell them at once.
        $this->assertSame([1], DB::table('products')->join('categories', 'categories.id', '=', 'category_id')->where('categories.type', 'service')->pluck('made_to_order')->map(fn ($v) => (int) $v)->unique()->values()->all());
        $this->assertSame(0, DB::table('products')->join('categories', 'categories.id', '=', 'category_id')->where('categories.type', 'drug')->where('made_to_order', true)->count());
    }

    public function test_undo_is_refused_once_an_imported_balance_has_been_collected(): void
    {
        $this->checked([...$this->uploads(), ...$this->financeUploads()])->set('confirmation', 'IMPORT hope-eyes')->call('startImport')->assertHasNoErrors();
        DB::table('sales')->update(['amount_paid' => 100]);

        Livewire::actingAs($this->admin)->test(ExternalImportComponent::class)->call('selectBatch', ExternalImportBatch::sole()->id)
            ->set('undoConfirmation', 'UNDO hope-eyes')->call('undoImport')->assertHasErrors('undo');
        $this->assertSame('completed', ExternalImportBatch::sole()->status);
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(2, DB::table('patients')->count());
    }

    public function test_with_a_bucket_attached_the_files_live_in_the_bucket_so_any_server_can_import(): void
    {
        config()->set('filesystems.disks.documents', ['driver' => 's3', 'bucket' => 'clinic-documents']);
        Storage::fake('documents');

        $this->checked();
        $batch = ExternalImportBatch::sole();
        $this->assertSame(['documents'], collect($batch->files)->pluck('disk')->unique()->values()->all());
        $this->assertNotEmpty(Storage::disk('documents')->allFiles($batch->stored_dir));
        $this->assertSame([], Storage::disk('local')->allFiles(), 'Nothing is left on the server that checked the files.');
        $this->assertSame(2, $batch->analysis['patients']['total'], 'The check read the files back from the bucket.');

        Livewire::actingAs($this->admin)->test(ExternalImportComponent::class)->call('selectBatch', $batch->id)
            ->set('staff.'.md5('name:dr. isaac asare poku'), (string) $this->doctor->id)
            ->set('confirmation', 'IMPORT hope-eyes')->call('startImport')->assertHasNoErrors();

        $batch->refresh();
        $this->assertSame('completed', $batch->status, (string) $batch->error);
        $this->assertSame(2, DB::table('patients')->where('clinic_id', $this->clinic->id)->count());
        $this->assertSame([], Storage::disk('documents')->allFiles('external-imports'), 'The bucket copy is removed after the import.');
        $this->assertSame([], Storage::disk('local')->allFiles(), 'The temporary copies made for reading are removed.');
    }

    public function test_undo_removes_exactly_what_was_imported(): void
    {
        $diagnoses = DB::table('diagnoses')->count();
        $this->imported()->set('undoConfirmation', 'UNDO hope-eyes')->call('undoImport')->assertHasNoErrors();

        $this->assertSame('rolled_back', ExternalImportBatch::sole()->status);
        foreach (['patients', 'consultations', 'cashier_patient_clearances', 'refractions', 'consultation_diagnosis', 'appointments', 'patient_legacy_medications', 'products', 'categories', 'external_import_rows'] as $table)
            $this->assertSame(0, DB::table($table)->count(), $table);
        $this->assertSame($diagnoses, DB::table('diagnoses')->count());
    }

    /** One stage of a staged capture: these patients' rows and folders only. */
    private function stage(array $numbers, string $name): array
    {
        $rows = array_map(fn ($line) => str_getcsv($line), explode("\r\n", ltrim($this->patientsCsv(), "\u{FEFF}")));
        $headers = array_shift($rows);
        $keep = array_filter(array_map(fn ($r) => array_combine($headers, $r), $rows), fn ($r) => in_array($r['Patients ID'], $numbers, true));
        $html = $this->recordsHtml();
        $sections = '';
        foreach ($numbers as $number) {
            preg_match('#<section class="px" id="p\d+">(?:(?!</section>).)*?'.preg_quote($number, '#').'.*?</section>#s', $html, $m);
            $sections .= $m[0];
        }

        return [
            UploadedFile::fake()->createWithContent($name.'-patients.csv', $this->csv($headers, array_values($keep))),
            UploadedFile::fake()->createWithContent($name.'-patient-records.html', '<!doctype html><html><head><meta charset="utf-8"></head><body>'.$sections.'</body></html>'),
        ];
    }

    private function importPart(array $files): ExternalImportBatch
    {
        $this->checked($files)->set('staff.'.md5('name:dr. isaac asare poku'), (string) $this->doctor->id)
            ->set('confirmation', 'IMPORT hope-eyes')->call('startImport')->assertHasNoErrors();
        $batch = ExternalImportBatch::latest('id')->first();
        $this->assertSame('completed', $batch->status, (string) $batch->error);

        return $batch;
    }

    public function test_a_clinic_copied_in_stages_is_imported_part_by_part_and_undone_newest_first(): void
    {
        $one = $this->importPart($this->stage(['KAS/0001/26'], 'stage-1'));
        $two = $this->importPart($this->stage(['KAS/0002/26'], 'stage-2'));
        $this->assertSame(['KAS/0001/26', 'KAS/0002/26'], DB::table('patients')->orderBy('pxnumber')->pluck('pxnumber')->all(), 'no ITE- renumbering across parts');
        $this->assertSame(3, DB::table('consultations')->count());

        // The same stage uploaded again adds nothing.
        $again = $this->importPart($this->stage(['KAS/0001/26'], 'stage-1-again'));
        $this->assertSame(1, $again->analysis['part']['already_imported']);
        $this->assertSame(0, $again->analysis['visits']);
        $this->assertSame(['already brought in by an earlier part' => 1], $again->result['skipped']['patients']);
        $this->assertSame(2, DB::table('patients')->count());
        $this->assertSame(3, DB::table('consultations')->count());

        // LISTS and ORDERS come without a patients file and link to the earlier parts.
        $lists = $this->importPart($this->financeUploads());
        $this->assertSame([], $lists->analysis['errors']);
        $this->assertSame(2, $lists->analysis['part']['earlier_patients']);
        $this->assertEquals(['count' => 3, 'total' => 450, 'unmatched' => 1], $lists->analysis['payments']);
        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->value('id');
        $amaVisit = DB::table('consultations')->where('patient_id', $ama)->whereDate('created_at', '2026-03-05')->first();
        $this->assertStringContainsString('Spectacle order 366 in the previous software, 05 Mar 2026:', $amaVisit->notes);
        $this->assertSame(2, DB::table('patient_legacy_payments')->count());
        $this->assertSame($amaVisit->id, (int) DB::table('sales')->sole()->consultation_id, 'the balance links to the earlier part\'s visit that day');

        // Importing LISTS and ORDERS twice adds no payment, balance or order note twice.
        $this->importPart($this->financeUploads());
        $this->assertSame(2, DB::table('patient_legacy_payments')->count());
        $this->assertSame(1, DB::table('sales')->count());
        $this->assertSame(1, substr_count(DB::table('consultations')->where('id', $amaVisit->id)->value('notes'), 'Spectacle order 366'));

        // Undo goes newest first: an earlier part is refused while a later one stands.
        $rollback = app(\App\Services\ExternalImport\ExternalImportRollback::class);
        try { $rollback->undo($one->fresh()); $this->fail('an earlier part was undone before the later ones'); } catch (\RuntimeException $e) { $this->assertStringContainsString('newest first', $e->getMessage()); }
        foreach (ExternalImportBatch::where('status', 'completed')->orderByDesc('id')->get() as $batch) $rollback->undo($batch);
        foreach (['patients', 'consultations', 'patient_legacy_payments', 'sales', 'external_import_rows'] as $table) $this->assertSame(0, DB::table($table)->count(), $table);
    }

    /** Ama's folder as it stood before her latest visit (yesterday): the first import, before a top-up. */
    private function amaBeforeHerLatestVisit(): array
    {
        [$csv, $html] = $this->stage(['KAS/0002/26'], 'first');
        $folder = $html->get();
        $cut = strrpos($folder, '<div class="page-break"></div>');

        return [$csv, UploadedFile::fake()->createWithContent('first-patient-records.html', substr($folder, 0, $cut).'</section></body></html>')];
    }

    public function test_a_top_up_brings_new_patients_and_the_visits_patients_already_here_had_since(): void
    {
        $first = $this->importPart($this->amaBeforeHerLatestVisit());
        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->value('id');
        $this->assertSame(1, DB::table('consultations')->where('patient_id', $ama)->count());
        $this->assertSame(1, DB::table('appointments')->where('patient_id', $ama)->count(), 'the review from the visit of 5 March');

        // The top-up holds Ama's whole folder (her old visit and yesterday's) and a patient registered since.
        $topUp = $this->importPart($this->stage(['KAS/0002/26', 'KAS/0001/26'], 'since'));
        $this->assertSame(1, $topUp->analysis['part']['later_visits']);
        $this->assertSame([], $topUp->analysis['patients']['no_folder'], 'patients already here are not listed as having no folder');
        $this->assertSame(['KAS/0001/26', 'KAS/0002/26'], DB::table('patients')->orderBy('pxnumber')->pluck('pxnumber')->all());
        $days = DB::table('consultations')->where('patient_id', $ama)->orderBy('created_at')->pluck('created_at')->map(fn ($d) => substr($d, 0, 10))->all();
        $this->assertSame(['2026-03-05', now()->subDay()->toDateString()], $days, 'only the visit after her last imported one is added');
        $this->assertSame(1, $topUp->result['created']['later visits for patients already here']);
        $this->assertSame(2, DB::table('appointments')->where('patient_id', $ama)->count(), 'yesterday\'s review is booked');

        // The same top-up again adds nothing.
        $again = $this->importPart($this->stage(['KAS/0002/26', 'KAS/0001/26'], 'since-again'));
        $this->assertSame(0, $again->analysis['part']['later_visits']);
        $this->assertSame(3, DB::table('consultations')->count());
        $this->assertSame(2, DB::table('appointments')->count(), 'Ama\'s two reviews; Yaw\'s is long past');

        // Undo newest first takes the top-up off and leaves the first import.
        $rollback = app(\App\Services\ExternalImport\ExternalImportRollback::class);
        $rollback->undo($again->fresh());
        $rollback->undo($topUp->fresh());
        $this->assertSame(1, DB::table('consultations')->count());
        $this->assertSame(['KAS/0002/26'], DB::table('patients')->pluck('pxnumber')->all());
        $this->assertSame('completed', $first->fresh()->status);
    }

    /** The insurance pages of a capture, and a directory naming Ama's insurer. */
    private function insuranceUploads(): array
    {
        $rows = array_map(fn ($line) => str_getcsv($line), explode("\r\n", ltrim($this->patientsCsv(), "\u{FEFF}")));
        $headers = array_shift($rows);
        $people = array_map(fn ($r) => array_combine($headers, $r), $rows);
        foreach ($people as &$p) if ($p['Patients ID'] === 'KAS/0002/26') { $p['Insurance Scheme'] = 'Glico Health Insurance'; $p['Insurance#'] = 'GL-77'; } else $p['Insurance Scheme'] = 'Non-Insured';

        return [
            UploadedFile::fake()->createWithContent('since-patients.csv', $this->csv($headers, $people)),
            UploadedFile::fake()->createWithContent('insurance-companies.csv', $this->csv(['Insurance Name', 'Type', 'Address', 'Contact #1'], [
                ['Insurance Name' => 'Glico Health Insurance', 'Type' => 'Private', 'Address' => 'Dfsdfdfsdsfds', 'Contact #1' => '3232323232'],
                ['Insurance Name' => 'Newmont Ghana Gold Ltd', 'Type' => 'Corporate', 'Address' => 'Plot No 40/41 Senchi Street', 'Contact #1' => '0307011852'],
                ['Insurance Name' => 'Non-Insured', 'Type' => 'None'],
            ])),
            UploadedFile::fake()->createWithContent('insured-services.csv', $this->csv(['ID', 'Insurance Company', 'Product/Service', 'Sell', 'Insured Price'], [
                ['ID' => '1', 'Insurance Company' => 'Glico Health Insurance', 'Product/Service' => 'Registration', 'Sell' => '50.00', 'Insured Price' => '10.00'],
                ['ID' => '2', 'Insurance Company' => 'Glico Health Insurance', 'Product/Service' => 'Registration', 'Sell' => '50.00', 'Insured Price' => '20.00'],
                ['ID' => '3', 'Insurance Company' => 'Glico Health Insurance', 'Product/Service' => 'Cycloplegic Refraction', 'Sell' => '30.00', 'Insured Price' => '0.00'],
                ['ID' => '4', 'Insurance Company' => 'Glico Health Insurance', 'Product/Service' => 'Laser Surgery', 'Sell' => '900.00', 'Insured Price' => '500.00'],
            ])),
            UploadedFile::fake()->createWithContent('insured-drugs.csv', $this->csv(['ID', 'Insurance Company', 'Drug Name', 'Sell', 'Insured Price'], [
                ['ID' => '1', 'Insurance Company' => 'Glico Health Insurance', 'Drug Name' => 'Latmo', 'Sell' => '0.00', 'Insured Price' => '60.00'],
            ])),
            UploadedFile::fake()->createWithContent('insurance-owed.csv', $this->csv(['Insurance', 'Invoice #', 'Date', 'Patient', 'Insure Cover', 'Top Up', 'Total Bill', 'Status'], [
                ['Insurance' => 'Glico Health Insurance', 'Invoice #' => '900', 'Date' => '2026-03-05', 'Patient' => 'Ama Serwaa', 'Insure Cover' => '₵40.00', 'Total Bill' => '₵40.00', 'Status' => 'Unpaid'],
                ['Insurance' => 'Glico Health Insurance', 'Invoice #' => '900', 'Date' => '2026-03-05', 'Patient' => 'Ama Serwaa', 'Insure Cover' => '₵60.00', 'Total Bill' => '₵60.00', 'Status' => 'Unpaid'],
                ['Insurance' => 'Glico Health Insurance', 'Invoice #' => '901', 'Date' => '2026-03-06', 'Patient' => 'Ama Serwaa', 'Insure Cover' => '₵70.00', 'Total Bill' => '₵70.00', 'Status' => 'Paid'],
                ['Insurance' => 'Glico Health Insurance', 'Invoice #' => '902', 'Date' => '2026-03-06', 'Patient' => 'Someone Unknown', 'Insure Cover' => '₵10.00', 'Total Bill' => '₵10.00', 'Status' => 'Unpaid'],
            ])),
        ];
    }

    public function test_insurers_their_prices_patients_and_unpaid_insurance_invoices_come_in_with_a_top_up(): void
    {
        $this->importPart($this->amaBeforeHerLatestVisit());
        $products = $this->importPart(array_slice($this->financeUploads(), 3)); // the price lists: Registration, Cycloplegic Refraction, Latmo
        $topUp = $this->importPart(array_merge($this->insuranceUploads(), [$this->stage(['KAS/0002/26', 'KAS/0001/26'], 'since')[1]]));

        $insurers = DB::table('insurers')->where('clinic_id', $this->clinic->id)->orderBy('name')->get();
        $this->assertSame(['Glico Health Insurance', 'Newmont Ghana Gold Ltd'], $insurers->pluck('name')->all(), '"Non-Insured" is not an insurer');
        $glico = $insurers->firstWhere('name', 'Glico Health Insurance');
        $this->assertNull($glico->contact_phone, 'iTestEMR\'s sample number is left out');
        $this->assertSame('0307011852', $insurers->firstWhere('name', 'Newmont Ghana Gold Ltd')->contact_phone);
        $this->assertSame('Corporate', $insurers->firstWhere('name', 'Newmont Ghana Gold Ltd')->scheme_type);

        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->first();
        $this->assertSame([(int) $glico->id, 'GL-77'], [(int) $ama->insurer_id, $ama->insurance_member_id], 'a patient from the first import is linked to her insurer');
        $this->assertNull(DB::table('patients')->where('pxnumber', 'KAS/0001/26')->value('insurer_id'));

        $rules = DB::table('insurer_coverage_rules as r')->join('products as p', 'p.id', '=', 'r.product_id')->where('r.insurer_id', $glico->id)->orderBy('p.name')->get(['p.name', 'r.coverage_type', 'r.coverage_value', 'r.tariff_price']);
        $this->assertSame(['Latmo', 'Registration'], $rules->pluck('name')->all(), 'price 0 and a product not in the list are left out');
        $this->assertEquals([60, 20], $rules->pluck('tariff_price')->map(fn ($v) => (float) $v)->all(), 'a product listed twice takes the higher price');
        $this->assertSame(['percent'], $rules->pluck('coverage_type')->unique()->values()->all());

        $claim = DB::table('insurance_claims')->sole();
        $this->assertSame([(int) $ama->id, (int) $glico->id, null, 'submitted', '2026-03-05', 'GL-77'], [(int) $claim->patient_id, (int) $claim->insurer_id, $claim->sale_id, $claim->status, $claim->submission_date, $claim->member_id]);
        $this->assertEquals(100, (float) $claim->claim_amount, 'the invoice\'s lines add up; paid invoices and unknown patients are left out');

        // Again: nothing twice. Undo the newest first: the links come off, Ama stays.
        $again = $this->importPart(array_merge($this->insuranceUploads(), [$this->stage(['KAS/0002/26', 'KAS/0001/26'], 'since-again')[1]]));
        $this->assertSame(2, DB::table('insurers')->count());
        $this->assertSame(2, DB::table('insurer_coverage_rules')->count());
        $this->assertSame(1, DB::table('insurance_claims')->count());
        $rollback = app(\App\Services\ExternalImport\ExternalImportRollback::class);
        $rollback->undo($again->fresh());
        $rollback->undo($topUp->fresh());
        $this->assertSame(0, DB::table('insurers')->count());
        $this->assertSame(0, DB::table('insurer_coverage_rules')->count());
        $this->assertSame(0, DB::table('insurance_claims')->count());
        $this->assertNull(DB::table('patients')->where('id', $ama->id)->value('insurer_id'));
        $this->assertSame('completed', $products->fresh()->status);
    }

    public function test_a_top_up_leaves_out_a_visit_on_a_day_the_clinic_already_saw_the_patient_here(): void
    {
        $this->importPart($this->amaBeforeHerLatestVisit());
        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->value('id');
        // Since the import the clinic saw Ama here yesterday, in this system.
        DB::table('cashier_patient_clearances')->insert(['clinic_id' => $this->clinic->id, 'branch_id' => $this->clinic->branches()->value('id'), 'uuid' => (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $this->doctor->id, 'patient_id' => $ama, 'payment_status' => 'Paid', 'doctor_status' => 1, 'clearance_date' => now()->subDay()->toDateString(), 'created_at' => now(), 'updated_at' => now()]);

        $topUp = $this->importPart($this->stage(['KAS/0002/26'], 'since'));
        $this->assertSame(0, $topUp->analysis['part']['later_visits']);
        $this->assertSame(1, DB::table('consultations')->where('patient_id', $ama)->count());
        $this->assertSame(2, DB::table('cashier_patient_clearances')->where('patient_id', $ama)->count());
    }

    public function test_undoing_the_lists_part_takes_its_order_notes_off_the_earlier_visits(): void
    {
        $this->importPart($this->stage(['KAS/0001/26', 'KAS/0002/26'], 'stage-1'));
        $ama = DB::table('patients')->where('pxnumber', 'KAS/0002/26')->value('id');
        $visit = DB::table('consultations')->where('patient_id', $ama)->whereDate('created_at', '2026-03-05')->first();
        $before = $visit->notes;

        $lists = $this->importPart($this->financeUploads());
        $this->assertNotSame($before, DB::table('consultations')->where('id', $visit->id)->value('notes'));
        app(\App\Services\ExternalImport\ExternalImportRollback::class)->undo($lists->fresh());

        $this->assertSame($before, DB::table('consultations')->where('id', $visit->id)->value('notes'), 'the visit notes are back as the stage left them');
        $this->assertSame(0, DB::table('patient_legacy_payments')->count());
        $this->assertSame(2, DB::table('patients')->count(), 'the stage itself stays');
    }

    public function test_a_date_written_with_a_comma_before_the_year_keeps_its_year(): void
    {
        // iTestEMR's Cash Credit writes "24 Dec, 2025"; read as-is it became 24 Dec of the current year (Advanced: balances dated in the future).
        $import = app(\App\Services\ExternalImport\ITestEmrImport::class);
        $this->assertSame('2025-12-24', $import->dateTime('24 Dec, 2025')->toDateString());
        $this->assertSame('2021-08-07', $import->dateTime('07 Aug, 2021')->toDateString());
        $this->assertSame('2025-12-24', $import->dateTime('Dec 24, 2025')->toDateString());
        $this->assertSame('2026-03-05', $import->dateTime('05-Mar-2026')->toDateString());
    }

    public function test_a_missing_date_written_as_zeros_comes_in_as_no_date(): void
    {
        // iTestEMR writes a missing date as 0000-00-00 (Advanced Eye Care: 1,383 patients in one stage); MySQL refuses the year -1 it reads as.
        $headers = ['Patients ID', 'Name', 'Sex', 'DOB', 'Contact', 'Next of Kin', 'First Visit', 'internal_id'];
        $this->importPart([UploadedFile::fake()->createWithContent('patients.csv', $this->csv($headers, [
            ['Patients ID' => 'KAS/0003/26', 'Name' => 'Esi No Dates', 'DOB' => '0000-00-00', 'First Visit' => '0000-00-00 00:00:00', 'internal_id' => '4'],
        ]))]);

        $esi = DB::table('patients')->where('pxnumber', 'KAS/0003/26')->sole();
        $this->assertNull($esi->dob);
        $this->assertSame(now()->toDateString(), substr($esi->created_at, 0, 10), 'no first visit: dated the day of the import');
    }

    public function test_a_zip_of_the_capture_works_like_the_separate_files(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'zip');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($this->uploads() as $file) $zip->addFromString('backup/'.$file->getClientOriginalName(), file_get_contents($file->getRealPath()));
        $zip->close();
        $this->checked([UploadedFile::fake()->createWithContent('eyes-of-hope.zip', file_get_contents($path))]);
        unlink($path);

        $this->assertSame([], ExternalImportBatch::sole()->analysis['errors']);
        $this->assertSame(3, ExternalImportBatch::sole()->analysis['visits']);
    }
}
