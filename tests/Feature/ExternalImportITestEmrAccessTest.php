<?php

namespace Tests\Feature;

use App\Models\{Clinic, ExternalImportBatch, User};
use App\Services\ExternalImport\{ITestEmrAccessConverter, ITestEmrImport, ITestEmrRecordsReader};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * The offline (MS Access) edition of iTestEMR: a dump of the .accdb tables (one CSV per table, as
 * PowerShell writes them — a BOM and every field quoted) is converted to the normal capture files,
 * then imported through the usual ITestEmrImport. Payments carry the patient number, so they match
 * exactly even when two patients share a name.
 */
class ExternalImportITestEmrAccessTest extends TestCase
{
    use GivesClinicsAccess, RefreshDatabase;

    private Clinic $clinic;
    private User $owner;
    private string $dump;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clinic = $this->activeClinic(['name' => 'Access Eyes', 'slug' => 'access-eyes']);
        $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->owner = User::factory()->create(['name' => 'Owner Person']);
        $this->clinic->users()->attach($this->owner->id, ['status' => 'active', 'is_default' => true, 'clinic_role' => 'Super Admin']);
        $this->dump = sys_get_temp_dir().'/itest-dump-'.Str::random(8);
        @mkdir($this->dump, 0775, true);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->dump.'/*') ?: []);
        @rmdir($this->dump);
        if ($this->staged) \Illuminate\Support\Facades\Storage::disk('local')->deleteDirectory($this->staged);
        parent::tearDown();
    }

    /** Writes one dumped table CSV the way PowerShell Export-Csv does: UTF-8 BOM and every field quoted. */
    private function table(string $name, array $headers, array $rows): void
    {
        $q = fn ($v) => '"'.str_replace('"', '""', (string) $v).'"';
        $lines = [implode(',', array_map($q, $headers))];
        foreach ($rows as $r) $lines[] = implode(',', array_map(fn ($h) => $q($r[$h] ?? ''), $headers));
        file_put_contents($this->dump.'/'.$name.'.csv', "\u{FEFF}".implode("\r\n", $lines)."\r\n");
    }

    /** A dump with two same-named patients, a check-in-only visit (blank ExamsDate) and two payments. */
    private function seedDump(): void
    {
        $this->table('EyePatientsID', ['PatientsID', 'FirstName', 'LastName', 'Sex', 'DOB', 'PatientContact1', 'DateOfFirstVisit', 'InsureScheme', 'InsureNumber', 'Residence', 'Occupation'], [
            ['PatientsID' => '1', 'FirstName' => 'Ama', 'LastName' => 'Mensah', 'Sex' => 'F', 'DOB' => '5/15/1960 12:00:00 AM', 'PatientContact1' => '0240000001', 'DateOfFirstVisit' => '4/2/2025 12:00:00 AM', 'InsureScheme' => 'Non-Insured', 'Residence' => 'Kasoa', 'Occupation' => 'Trader'],
            ['PatientsID' => '2', 'FirstName' => 'Ama', 'LastName' => 'Mensah', 'Sex' => 'F', 'DOB' => '6/20/1985 12:00:00 AM', 'PatientContact1' => '0240000002', 'DateOfFirstVisit' => '4/3/2025 12:00:00 AM', 'InsureScheme' => 'Non-Insured'],
        ]);
        $this->table('EyeExamsID', ['ExamsID', 'PatientsID', 'ExamsDate', 'ExamsTime', 'ClinicVisitDate', 'Clinician', 'ConsultingRoom'], [
            ['ExamsID' => '10', 'PatientsID' => '1', 'ExamsDate' => '4/2/2025 12:00:00 AM', 'ExamsTime' => '12/30/1899 9:18:00 AM', 'Clinician' => 'Dr. Marie Aikins', 'ConsultingRoom' => 'Room 1'],
            // Blank ExamsDate: a check-in-only visit, dated from ClinicVisitDate.
            ['ExamsID' => '11', 'PatientsID' => '2', 'ExamsDate' => '', 'ClinicVisitDate' => '4/3/2025 12:00:00 AM', 'Clinician' => 'Dr. Marie Aikins'],
        ]);
        $this->table('EyeExamsHx', ['ExamsID', 'PC', 'PMHx', 'DrugHx'], [
            ['ExamsID' => '10', 'PC' => 'Blurred vision', 'PMHx' => 'Hypertension', 'DrugHx' => 'None'],
        ]);
        $this->table('EyeExamsDiagnosis', ['ExamsID', 'Diagnosis', 'EyeAffected'], [
            ['ExamsID' => '10', 'Diagnosis' => 'Myopia', 'EyeAffected' => 'BE'],
        ]);
        $this->table('EyeExamsMed', ['ExamsID', 'DrugName', 'DrugFreq', 'DrugDosageDuration', 'ExtRx'], [
            ['ExamsID' => '10', 'DrugName' => 'Timolol Drops', 'DrugFreq' => 'bid', 'DrugDosageDuration' => '1 month', 'ExtRx' => 'False'],
        ]);
        $this->table('AntPostAssessment', ['ExamsID', 'Cornea_OD', 'Cornea_OS', 'AC_OD', 'AC_OS', 'AntRemarks'], [
            ['ExamsID' => '10', 'Cornea_OD' => 'Clear', 'Cornea_OS' => 'Hazy', 'AC_OD' => 'Deep', 'AC_OS' => 'Deep', 'AntRemarks' => 'Mild injection'],
        ]);
        $this->table('FundusAssessment', ['ExamsID', 'Disc_OD', 'Disc_OS', 'CDR_OD', 'CDR_OS', 'FundusRemarks'], [
            ['ExamsID' => '10', 'Disc_OD' => 'Pink', 'Disc_OS' => 'Pink', 'CDR_OD' => '0.3', 'CDR_OS' => '0.4', 'FundusRemarks' => 'Reviewed'],
        ]);
        $this->table('PaFiles', ['PaFilesID', 'ExamsID', 'PatientsID', 'FileName', 'DatePaFile', 'PaFile'], [
            ['PaFilesID' => '1', 'ExamsID' => '10', 'PatientsID' => '1', 'FileName' => 'VFT', 'DatePaFile' => '4/2/2025 12:00:00 AM', 'PaFile' => '\\\\server\\x\\1'],
        ]);
        $this->table('EyeExamsRef', ['ExamsID', 'AutoRef', 'SphereOD', 'CylOD', 'AxisOD', 'VAOD', 'SphereOS', 'SRxAdd', 'PD', 'DoneBy'], [
            ['ExamsID' => '10', 'AutoRef' => 'OD.+1.75/-2.25*45', 'SphereOD' => '1.75', 'CylOD' => '-2.25', 'AxisOD' => '45', 'VAOD' => '6/6', 'SphereOS' => '1.50', 'SRxAdd' => '+1.00', 'PD' => '62', 'DoneBy' => 'Dr. Marie Aikins'],
        ]);
        $this->table('EyeSpecsRx', ['ExamsID', 'SphereOD', 'CylOD', 'AxisOD', 'SpecsType'], [
            ['ExamsID' => '10', 'SphereOD' => '1.75', 'CylOD' => '-2.25', 'AxisOD' => '45', 'SpecsType' => 'SINGLE-DISTANCE'],
        ]);
        // Two payments: one for each same-named patient, by invoice. Name alone is ambiguous; the number is not.
        $this->table('PayInvoiceID', ['PayInvoiceID', 'PatientsID', 'Invoicedate', 'ExamsID'], [
            ['PayInvoiceID' => '5001', 'PatientsID' => '1', 'Invoicedate' => '4/2/2025 12:00:00 AM', 'ExamsID' => '10'],
            ['PayInvoiceID' => '5002', 'PatientsID' => '2', 'Invoicedate' => '4/3/2025 12:00:00 AM', 'ExamsID' => '11'],
        ]);
        $this->table('PaymentID', ['ID', 'PaymentID', 'PayInvoiceID', 'AmountPaid', 'Balance', 'PaymentDate', 'PaymentMode', 'PayStaff'], [
            ['ID' => '1', 'PaymentID' => '9001', 'PayInvoiceID' => '5001', 'AmountPaid' => '150', 'Balance' => '0', 'PaymentDate' => '4/2/2025 12:00:00 AM', 'PaymentMode' => 'Cash', 'PayStaff' => 'Cashier A'],
            ['ID' => '2', 'PaymentID' => '9002', 'PayInvoiceID' => '5002', 'AmountPaid' => '80', 'Balance' => '40', 'PaymentDate' => '4/3/2025 12:00:00 AM', 'PaymentMode' => 'Cash', 'PayStaff' => 'Cashier A'],
        ]);
        $this->table('EyeSpecsOrders', ['SpecsOrdersID', 'PatientsID', 'DateDispensed', 'FrameFullcode', 'CostOfFrame', 'CostTotal', 'SpecsType'], [
            ['SpecsOrdersID' => '77', 'PatientsID' => '1', 'DateDispensed' => '4/2/2025 12:00:00 AM', 'FrameFullcode' => 'FR-100', 'CostOfFrame' => '120', 'CostTotal' => '320', 'SpecsType' => 'SINGLE-DISTANCE'],
        ]);
        $this->table('AppointmentTime', ['PatientsID', 'AppDate', 'AppTime', 'Seen'], [
            ['PatientsID' => '1', 'AppDate' => now()->addMonths(2)->format('n/j/Y').' 12:00:00 AM', 'AppTime' => '12/30/1899 9:30:00 AM', 'Seen' => 'False'],
        ]);
        $this->table('EyeFramesInventory', ['ID', 'FrameCode', 'SellingPrice', 'FrameBuyCost'], [
            ['ID' => '1', 'FrameCode' => 'FR-100', 'SellingPrice' => '120', 'FrameBuyCost' => '60'],
        ]);
        $this->table('LensPrices', ['LensID', 'LensType', 'Cost', 'Price', 'SphereRange'], [
            ['LensID' => '1', 'LensType' => 'CR39', 'Cost' => '20', 'Price' => '80', 'SphereRange' => '-6 to +6'],
        ]);
        $this->table('EyeDrugInventory', ['DrugID', 'DrugName', 'DrugQuantityBought', 'UnitPrice', 'sellingPrice', 'InActive'], [
            ['DrugID' => '1', 'DrugName' => 'Timolol Drops', 'DrugQuantityBought' => '10', 'UnitPrice' => '15', 'sellingPrice' => '30', 'InActive' => 'False'],
        ]);
        $this->table('AccessoryID', ['AccessoryID', 'NameAccessory', 'SellingPrice', 'QuantityBought', 'QuantitySold'], [
            ['AccessoryID' => '1', 'NameAccessory' => 'Lens Cloth', 'SellingPrice' => '5', 'QuantityBought' => '50', 'QuantitySold' => '10'],
        ]);
        $this->table('ProductsID', ['ProductsID', 'ProductName', 'ProductBill', 'Surgery', 'Investigations'], [
            ['ProductsID' => '1', 'ProductName' => 'Consultation', 'ProductBill' => '50', 'Surgery' => 'False', 'Investigations' => 'False'],
        ]);
    }

    private function convert(): string
    {
        $this->seedDump();
        $out = sys_get_temp_dir().'/itest-cap-'.Str::random(8);
        app(ITestEmrAccessConverter::class)->convert($this->dump, $out);

        return $out;
    }

    private function batchFrom(string $capture): ExternalImportBatch
    {
        // Stage the capture on the local disk with relative paths, as the import UI stores uploads.
        $rel = 'itest-test/'.Str::random(8);
        $disk = \Illuminate\Support\Facades\Storage::disk('local');
        $files = [];
        foreach (glob($capture.'/*') as $path) {
            $name = basename($path);
            $disk->put($rel.'/'.$name, file_get_contents($path));
            $files[] = ['name' => $name, 'path' => $rel.'/'.$name, 'disk' => 'local'];
        }
        $this->staged = $rel;
        $branchId = (int) DB::table('branches')->where('clinic_id', $this->clinic->id)->value('id');

        return ExternalImportBatch::create([
            'uuid' => (string) Str::uuid(), 'clinic_id' => $this->clinic->id, 'branch_id' => $branchId,
            'source' => 'itestemr', 'status' => 'uploaded', 'stored_dir' => $rel,
            'files' => $files, 'settings' => [], 'created_by' => $this->owner->id,
        ]);
    }

    private ?string $staged = null;

    public function test_the_converter_writes_capture_files_a_records_page_and_a_quoted_first_column(): void
    {
        $capture = $this->convert();
        $patients = file_get_contents($capture.'/patients.csv');
        // The first column survives the BOM + all-fields-quoted dump (the CsvTableReader BOM fix).
        $this->assertStringContainsString('Ama Mensah', $patients);
        $records = file_get_contents($capture.'/records.html');
        $this->assertTrue(ITestEmrRecordsReader::looks($records), 'the generated records page is recognised as iTestEMR folders');
        $folders = app(ITestEmrRecordsReader::class)->read($capture.'/records.html');
        $this->assertCount(2, $folders);
        $this->assertSame(['1', '2'], array_column($folders, 'number'));
        // The check-in-only visit (blank ExamsDate) is dated from ClinicVisitDate.
        $this->assertSame('2025-04-03', $folders[1]['visits'][0]['date']);
        // Payment carries the patient number for exact matching.
        $this->assertStringContainsString('Patient ID', file_get_contents($capture.'/payments.csv'));

        array_map('unlink', glob($capture.'/*'));
        @rmdir($capture);
    }

    public function test_importing_the_converted_capture_matches_payments_by_number_not_name(): void
    {
        $capture = $this->convert();
        $batch = $this->batchFrom($capture);

        $report = app(ITestEmrImport::class)->analyze($batch);
        $this->assertSame([], $report['errors']);
        $this->assertSame(2, $report['patients']['total']);
        $this->assertSame(2, $report['visits']);
        $this->assertSame(0, $report['payments']['unmatched'], 'both payments match by patient number despite the shared name');
        $this->assertSame(2, $report['payments']['count']);
        $this->assertEqualsWithDelta(230.0, $report['payments']['total'], 0.001);
        $this->assertSame(1, $report['balances']['count']);

        $batch->settings = ['owner_id' => $this->owner->id, 'include' => ['new_diagnoses' => true, 'appointments' => true, 'items' => true, 'balances' => true], 'staff' => []];
        app(ITestEmrImport::class)->commit($batch);

        $this->assertSame(2, DB::table('consultations')->where('clinic_id', $this->clinic->id)->count());
        $this->assertSame(2, DB::table('patient_legacy_payments')->where('clinic_id', $this->clinic->id)->count());

        // Anterior/posterior segment findings and the scanned document are folded into the visit record.
        $byNumberP = DB::table('patients')->where('clinic_id', $this->clinic->id)->pluck('id', 'pxnumber');
        $visit = DB::table('consultations')->where('patient_id', $byNumberP['1'])->first();
        $this->assertStringContainsString('Anterior segment: Cornea OD Clear / OS Hazy; AC Deep', $visit->others);
        $this->assertStringContainsString('Posterior segment: Disc Pink; CDR OD 0.3 / OS 0.4', $visit->others);
        $this->assertStringContainsString('Scanned documents: VFT', $visit->others);
        $this->assertStringContainsString('Examination notes: Mild injection; Reviewed', $visit->others);

        // The GHS 150 payment went to patient #1 and the GHS 80 to patient #2 — by number, not name.
        $byNumber = DB::table('patients')->where('clinic_id', $this->clinic->id)->pluck('id', 'pxnumber');
        $this->assertSame('150.00', (string) DB::table('patient_legacy_payments')->where('patient_id', $byNumber['1'])->value('amount'));
        $this->assertSame('80.00', (string) DB::table('patient_legacy_payments')->where('patient_id', $byNumber['2'])->value('amount'));

        array_map('unlink', glob($capture.'/*'));
        @rmdir($capture);
    }
}
