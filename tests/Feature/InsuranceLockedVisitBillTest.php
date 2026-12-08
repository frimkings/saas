<?php

namespace Tests\Feature;

use App\Livewire\Cashier\CashierPatientClearanceComponent;
use App\Livewire\POSComponent;
use App\Models\Cart;
use App\Models\CashierPatientClearance;
use App\Models\Category;
use App\Models\Consultations;
use App\Models\InsuranceClaim;
use App\Models\Insurer;
use App\Models\InsurerCoverageRule;
use App\Models\Patient;
use App\Models\Product;
use App\Models\Sales;
use App\Models\User;
use App\Services\Insurance\InsuranceBilling;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/**
 * Items the doctor adds after the visit's insurer claim was sent still go to the
 * insurer: on a bill of their own with a new claim. The sent claim is not changed.
 */
class InsuranceLockedVisitBillTest extends TestCase
{
    use GivesClinicsAccess, DatabaseTransactions;

    public function test_items_added_after_the_claim_was_sent_go_on_a_new_claim(): void
    {
        $this->startOfflineTrial();
        foreach (['Cashier', 'Manager', 'Super Admin', 'Doctor'] as $role) {
            Role::findOrCreate($role, 'web');
        }
        $cashier = User::factory()->create();
        $cashier->assignRole(['Cashier', 'Manager']);
        $this->actingAs($cashier);

        $insurer = Insurer::create(['name' => 'Locked Health ' . uniqid(), 'scheme_type' => 'Private', 'active' => true]);
        $patient = Patient::factory()->create(['user_id' => $cashier->id, 'insurer_id' => $insurer->id, 'insurance_member_id' => 'MEM-9']);
        $services = Category::factory()->create(['user_id' => $cashier->id, 'name' => 'Clinical Services ' . uniqid(), 'type' => 'service']);
        $drugs = Category::factory()->create(['user_id' => $cashier->id, 'name' => 'Eye Drops ' . uniqid(), 'type' => 'drug']);
        $consult = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $services->id, 'selling_price' => 200, 'cost_price' => 50, 'quantity' => 20]);
        $drops = Product::factory()->create(['user_id' => $cashier->id, 'category_id' => $drugs->id, 'selling_price' => 100, 'cost_price' => 25, 'quantity' => 20]);
        InsurerCoverageRule::create(['insurer_id' => $insurer->id, 'category_id' => $drugs->id, 'coverage_type' => 'percent', 'coverage_value' => 100]);

        // Paid clearance; its visit bill is still open and its claim has been sent.
        Livewire::test(CashierPatientClearanceComponent::class)
            ->set('patientClearanceId', $patient->id)
            ->set('patientName', $patient->name)
            ->call('createClearance', (string) $consult->id, json_encode([['method' => 'cash', 'amount' => 200]]));
        $clearance = CashierPatientClearance::where('patient_id', $patient->id)->latest('id')->firstOrFail();
        $visitBill = Sales::findOrFail($clearance->sale_id);
        $visitBill->update(['bill_status' => 'open', 'insurer_id' => $insurer->id, 'insurer_amount' => 50, 'total_amount' => 250]);
        app(InsuranceBilling::class)->syncDraftClaim($visitBill->fresh())->update(['status' => 'submitted', 'submission_date' => today()]);
        $before = $visitBill->fresh()->only(['total_amount', 'insurer_amount', 'bill_version']);

        // The doctor then prescribes drops.
        $consultation = Consultations::create(['patient_id' => $patient->id, 'user_id' => $cashier->id, 'clearance_id' => $clearance->id, 'chiefComplaint' => 'Review']);
        Cart::create(['patient_id' => $patient->id, 'consultation_id' => $consultation->id, 'product_id' => $drops->id, 'dispensed_by' => $cashier->id, 'quantity' => 1, 'price' => 100, 'total' => 100, 'status' => 'pending', 'purchased' => false]);

        $component = Livewire::test(POSComponent::class)
            ->call('selectPatient', $patient->id)
            ->set('billInsurer', false)
            ->set('billInsurer', true)
            ->assertSet('amountDue', 0.0);
        $key = $component->get('checkoutIdempotencyKey');
        $component->call('checkout')->assertHasNoErrors();

        $newBill = Sales::where('idempotency_key', $key)->firstOrFail();
        $this->assertNotSame($visitBill->id, $newBill->id);
        $this->assertSame((int) $insurer->id, (int) $newBill->insurer_id);
        $this->assertSame('100.00', InsuranceClaim::where('sale_id', $newBill->id)->value('claim_amount'));
        $this->assertSame($before, $visitBill->fresh()->only(['total_amount', 'insurer_amount', 'bill_version']));
    }
}
