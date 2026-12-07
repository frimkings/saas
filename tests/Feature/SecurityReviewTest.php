<?php

namespace Tests\Feature;

use App\Models\Clinic;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\PurchaseOrder;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/** Holes found in the security review of 2026-12-06 (docs/security-assessment-2026-12-06.md) stay closed. */
class SecurityReviewTest extends TestCase
{
    use GivesClinicsAccess, RefreshDatabase;

    private Clinic $clinic;
    private int $branchId;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.enabled', true);
        $this->clinic = $this->activeClinic(['name' => 'Review Clinic', 'slug' => 'review-clinic']);
        $this->branchId = $this->clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true])->id;
    }

    private function staff(string $role): User
    {
        $user = User::factory()->create(['password' => Hash::make('Correct-horse-9')]);
        $roleModel = Role::firstOrCreate(['name' => $role, 'guard_name' => 'web']);
        $user->assignRole($roleModel);
        $this->clinic->users()->attach($user, ['status' => 'active', 'is_default' => true]);
        DB::table('branch_user')->insert(['branch_id' => $this->branchId, 'user_id' => $user->id, 'status' => 'active', 'is_default' => true]);
        DB::table('branch_user_role')->insert(['branch_id' => $this->branchId, 'user_id' => $user->id, 'role_id' => $roleModel->id]);
        app(TenantContext::class)->set($user, $this->clinic, $this->clinic->branches()->first(), [$this->branchId]);
        Setting::getSettings()->forceFill(['clinic_address' => '1 Test St', 'clinic_contact' => '0200000000', 'clinic_email' => 'c@example.test'])->save();

        return $user->fresh();
    }

    private function tenantSession(): array
    {
        return [config('tenancy.session_keys.clinic') => $this->clinic->id, config('tenancy.session_keys.branch') => $this->branchId];
    }

    private function document(User $by, Patient $patient, ?int $scanOrderId = null): PatientDocument
    {
        return PatientDocument::create([
            'patient_id' => $patient->id, 'uploaded_by' => $by->id, 'document_type' => 'scan', 'title' => 'OCT',
            'file_path' => 'private/scan.pdf', 'original_name' => 'scan.pdf', 'mime_type' => 'application/pdf', 'file_size' => 10,
            'storage_disk' => 'local', 'scan_order_id' => $scanOrderId,
        ]);
    }

    public function test_hosted_clinic_owner_cannot_download_the_installation_backup(): void
    {
        $this->app['env'] = 'production';
        Storage::fake('backups');
        Storage::disk('backups')->put('Nexus/2026-12-06.sql', '-- dump of every clinic');
        $owner = $this->staff('Super Admin');

        $this->actingAs($owner)->withSession($this->tenantSession())
            ->get(route('admin.backup.download', ['filename' => base64_encode('Nexus/2026-12-06.sql')]))
            ->assertForbidden();
    }

    public function test_a_doctor_opens_a_patients_clinical_document(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/scan.pdf', '%PDF-1.4 test');
        $doctor = $this->staff('Doctor');
        $document = $this->document($doctor, Patient::factory()->create());

        $this->actingAs($doctor)->withSession($this->tenantSession())
            ->get(route('patient-documents.show', $document->id))->assertOk();
    }

    public function test_a_cashier_cannot_open_a_patients_clinical_document(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/scan.pdf', '%PDF-1.4 test');
        $doctor = $this->staff('Doctor');
        $document = $this->document($doctor, Patient::factory()->create());
        $cashier = $this->staff('Cashier');

        $this->actingAs($cashier)->withSession($this->tenantSession())
            ->get(route('patient-documents.show', $document->id))->assertForbidden();
    }

    public function test_the_scan_desk_still_opens_scan_results(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('private/scan.pdf', '%PDF-1.4 test');
        $cashier = $this->staff('Cashier');
        $patient = Patient::factory()->create();
        $orderId = DB::table('scan_orders')->insertGetId([
            'clinic_id' => $this->clinic->id, 'branch_id' => $this->branchId, 'order_number' => 'SC-TEST-1',
            'patient_id' => $patient->id, 'source' => 'self', 'status' => 'reported', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $document = $this->document($cashier, $patient, $orderId);

        $this->actingAs($cashier)->withSession($this->tenantSession())
            ->get(route('patient-documents.show', $document->id))->assertOk();
    }

    public function test_login_locks_after_five_wrong_passwords(): void
    {
        $user = $this->staff('Cashier');
        auth()->logout();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/login', ['login' => $user->email, 'password' => 'wrong-'.$i]);
        }
        $this->post('/login', ['login' => $user->email, 'password' => 'Correct-horse-9']);

        $this->assertGuest();
    }

    public function test_supplier_name_is_escaped_on_the_purchase_orders_page(): void
    {
        $owner = $this->staff('Super Admin');
        $supplier = Supplier::create(['name' => '<img src=x onerror=alert(1337)>']);
        PurchaseOrder::create(['po_number' => 'PO-REVIEW-1', 'supplier_id' => $supplier->id, 'status' => 'draft',
            'order_date' => now()->toDateString(), 'total_amount' => 0, 'created_by' => $owner->id]);

        $this->actingAs($owner)->withSession($this->tenantSession())->get(route('admin.purchase-orders'))
            ->assertOk()
            ->assertSee('PO-REVIEW-1')
            ->assertDontSee('<img src=x onerror=alert(1337)>', false)
            ->assertSee('&lt;img src=x onerror=alert(1337)&gt;', false);
    }
}
