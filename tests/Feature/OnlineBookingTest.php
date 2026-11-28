<?php

namespace Tests\Feature;

use App\Livewire\Secretary\AppointmentsComponent;
use App\Models\{Appointments, Branch, Clinic, ClinicSubscription, OnlineBooking, Patient, SubscriptionPlan, User};
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{Crypt, DB};
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Online booking end to end: the public page (on our address and on a clinic's own domain), its
 * bot guards, and the front desk confirming or declining the request.
 */
class OnlineBookingTest extends TestCase
{
    use RefreshDatabase;

    private function tenant(string $role = 'Secretary'): array
    {
        config(['tenancy.enabled' => true]);
        $user = User::factory()->create();
        $clinic = Clinic::create(['name' => 'Clear Sight', 'slug' => 'clear-sight', 'deployment_mode' => 'hosted']);
        $branch = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true, 'contact' => '0302000000']);
        $clinic->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($user->id, ['status' => 'active', 'is_default' => true]);
        DB::table('branch_user_role')->insert(['branch_id' => $branch->id, 'user_id' => $user->id,
            'role_id' => Role::findOrCreate($role, 'web')->id, 'created_at' => now(), 'updated_at' => now()]);
        $user->assignRole($role);
        Role::findOrCreate('Doctor', 'web'); // the booking panel lists the branch's doctors
        $plan = SubscriptionPlan::create(['name' => 'Plan', 'code' => 'plan', 'included_branches' => 2, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => ['*'], 'base_price' => 10, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth()]);

        return compact('user', 'clinic', 'branch');
    }

    private function enterAs(array $t): void
    {
        app(TenantContext::class)->set($t['user'], $t['clinic'], $t['branch'], [$t['branch']->id]);
        $this->actingAs($t['user']);
    }

    private function form(array $t, array $overrides = []): array
    {
        return $overrides + [
            'branch' => $t['branch']->id, 'name' => 'Kofi Mensah', 'phone' => '024 123 4567', 'gender' => 'Male',
            'service' => 'Eye examination', 'preferred_date' => today()->addDays(2)->toDateString(), 'preferred_time' => 'afternoon',
            'notes' => 'Blurry at night', 'website' => '', 'started' => Crypt::encryptString((string) now()->subMinute()->timestamp),
        ];
    }

    public function test_the_page_opens_only_once_a_branch_switches_booking_on(): void
    {
        $t = $this->tenant();
        $this->get('/book/clear-sight')->assertOk()->assertSee("Online booking isn't open", false)->assertDontSee('Request appointment');

        $t['branch']->update(['online_booking_enabled' => true]);
        $this->get('/book/clear-sight')->assertOk()->assertSee('Clear Sight')->assertSee('Request appointment');
        $this->get('/book/no-such-clinic')->assertNotFound();
    }

    public function test_a_request_waits_for_the_desk_and_a_repeat_updates_it(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['online_booking_enabled' => true]);

        $this->followingRedirects()->post('/book/clear-sight', $this->form($t))->assertOk()->assertSee('Request sent')->assertSee('024 123 4567');
        $this->post('/book/clear-sight', $this->form($t, ['phone' => '+233 24 123 4567', 'preferred_time' => 'morning']))->assertStatus(303);
        $this->get('/book/clear-sight?sent=not-a-request')->assertOk()->assertDontSee('Request sent');

        $bookings = OnlineBooking::withoutGlobalScopes()->get();
        $this->assertCount(1, $bookings, 'Same phone within a day: one request.');
        $this->assertSame('pending', $bookings[0]->status);
        $this->assertSame('morning', $bookings[0]->preferred_time);
        $this->assertSame((int) $t['branch']->id, (int) $bookings[0]->branch_id);
        $this->assertSame(0, Patient::withoutGlobalScopes()->count(), 'Nobody is registered until the desk confirms.');
    }

    public function test_bots_and_bad_input_are_turned_away(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['online_booking_enabled' => true]);

        $this->post('/book/clear-sight', $this->form($t, ['website' => 'http://spam.example']))->assertStatus(422);
        $this->post('/book/clear-sight', $this->form($t, ['started' => Crypt::encryptString((string) now()->timestamp)]))->assertStatus(422);
        $this->post('/book/clear-sight', $this->form($t, ['started' => 'forged']))->assertStatus(422);
        $this->post('/book/clear-sight', $this->form($t, ['preferred_date' => today()->subDay()->toDateString()]))
            ->assertStatus(422)->assertSee('Choose today or a later day.');
        $this->post('/book/clear-sight', $this->form($t, ['phone' => 'call me']))->assertStatus(422)->assertSee('Enter a phone number');
        $this->assertSame(0, OnlineBooking::withoutGlobalScopes()->count());

        // Three bot hits above count towards the hourly limit; two more real ones fill it.
        $this->post('/book/clear-sight', $this->form($t, ['phone' => '0201111111']))->assertStatus(303);
        $this->post('/book/clear-sight', $this->form($t, ['phone' => '0202222222']))->assertStatus(303);
        $this->post('/book/clear-sight', $this->form($t, ['phone' => '0203333333']))->assertStatus(429)->assertSee('Too many requests');
        $this->assertSame(2, OnlineBooking::withoutGlobalScopes()->count());
    }

    public function test_the_clinics_own_domain_shows_only_its_booking_page(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['online_booking_enabled' => true]);
        $t['clinic']->update(['domain' => 'HTTPS://Book.ClearSight.test/']);
        $this->assertSame('book.clearsight.test', $t['clinic']->fresh()->domain);
        $this->assertSame('https://book.clearsight.test', $t['clinic']->fresh()->bookingUrl());

        $this->get('http://book.clearsight.test/')->assertOk()->assertSee('Request appointment');
        $this->get('http://book.clearsight.test/login')->assertRedirect('/');
        $this->get('http://book.clearsight.test/secretary/appointments')->assertRedirect('/');
        $this->followingRedirects()->post('http://book.clearsight.test/', $this->form($t))->assertOk()->assertSee('Request sent');
        $this->assertSame(1, OnlineBooking::withoutGlobalScopes()->count());

        // Our own address is untouched, and an unknown domain falls through to the app.
        // (Full addresses: the test client otherwise reuses the last host it was sent to.)
        $this->get(rtrim(config('app.url'), '/').'/book/clear-sight')->assertOk()->assertSee('Request appointment');
        $this->get('http://unknown.example.test/book/clear-sight')->assertOk()->assertSee('Request appointment');
    }

    public function test_the_desk_confirms_a_new_patient_and_matches_a_returning_one(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['online_booking_enabled' => true]);
        $this->post('/book/clear-sight', $this->form($t))->assertStatus(303);
        $this->post('/book/clear-sight', $this->form($t, ['name' => 'Ama Owusu', 'phone' => '0559876543', 'gender' => 'Female']))->assertStatus(303);
        $this->enterAs($t);
        $returning = Patient::createWithGeneratedPxNumber(['user_id' => $t['user']->id, 'name' => 'Ama Owusu', 'contact' => '+233559876543', 'gender' => 'Female']);
        [$kofi, $ama] = OnlineBooking::orderBy('id')->get()->all();

        $page = Livewire::test(AppointmentsComponent::class)->set('activeFilter', 'online')
            ->assertSee('Kofi Mensah')->assertSee('Same phone as Ama Owusu');

        $page->call('openOnlineBooking', $kofi->id)
            ->assertSet('bookingPatientId', '')->assertSet('bookingGender', 'Male')->assertSet('bookingTime', '14:00')
            ->set('bookingTime', '15:30')->call('confirmOnlineBooking')->assertHasNoErrors();
        $kofi->refresh();
        $this->assertSame('converted', $kofi->status);
        $this->assertSame((int) $t['user']->id, (int) $kofi->handled_by);
        $patient = Patient::findOrFail($kofi->converted_patient_id);
        $this->assertSame(['Kofi Mensah', '024 123 4567', 'Male', null], [$patient->name, $patient->contact, $patient->gender, $patient->address]);
        $appointment = Appointments::findOrFail($kofi->converted_appointment_id);
        $this->assertSame('Confirmed', $appointment->status);
        $this->assertSame(today()->addDays(2)->setTime(15, 30)->toDateTimeString(), $appointment->scheduled_at->toDateTimeString());
        $this->assertStringContainsString('Blurry at night', $appointment->notes);

        $page->call('openOnlineBooking', $ama->id)->assertSet('bookingPatientId', (string) $returning->id)->call('confirmOnlineBooking');
        $this->assertSame((int) $returning->id, (int) $ama->fresh()->converted_patient_id);
        $this->assertSame(2, Patient::count(), 'The returning patient is not registered twice.');

        // Handled twice (another desk got there first): nothing more happens.
        $page->set('handlingBookingId', $kofi->id)->call('confirmOnlineBooking');
        $this->assertSame(2, Appointments::count());
    }

    public function test_a_new_patient_needs_a_gender_and_the_desk_can_decline(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['online_booking_enabled' => true, 'public_booking_key' => 'site-key']);
        $this->postJson('/api/v1/appointments', ['booking_key' => 'site-key', 'name' => 'Yaw', 'phone' => '0277000000'])->assertCreated();
        $this->postJson('/api/v1/appointments', ['booking_key' => 'site-key', 'name' => 'Esi', 'phone' => '0277111111'])->assertCreated();
        $this->enterAs($t);
        [$yaw, $esi] = OnlineBooking::orderBy('id')->get()->all();

        Livewire::test(AppointmentsComponent::class)->set('activeFilter', 'online')
            ->call('openOnlineBooking', $yaw->id)->call('confirmOnlineBooking')->assertHasErrors('bookingGender')
            ->call('startDeclineOnlineBooking', $esi->id)->set('declineReason', 'We are closed that week')->set('declineTell', false)
            ->call('declineOnlineBooking');

        $this->assertSame('pending', $yaw->fresh()->status);
        $this->assertSame(['cancelled', 'We are closed that week'], [$esi->fresh()->status, $esi->fresh()->decline_reason]);
        $this->assertSame(0, Patient::count());
    }

    public function test_website_form_needs_booking_switched_on_and_every_branch_has_a_key(): void
    {
        $t = $this->tenant();
        $t['branch']->update(['public_booking_key' => 'site-key']);
        $this->postJson('/api/v1/appointments', ['booking_key' => 'site-key', 'name' => 'Yaw', 'phone' => '0277000000'])->assertStatus(503);
        $this->postJson('/api/v1/appointments', ['booking_key' => 'wrong', 'name' => 'Yaw', 'phone' => '0277000000'])->assertNotFound();

        $new = $t['clinic']->branches()->create(['code' => 'KSI', 'name' => 'Kumasi', 'is_active' => true]);
        $this->assertSame(48, strlen((string) $new->public_booking_key));
    }

    public function test_only_the_owner_switches_booking_on_or_makes_a_new_key(): void
    {
        $desk = $this->tenant();
        $this->enterAs($desk);
        Livewire::test(AppointmentsComponent::class)->call('toggleOnlineBooking', $desk['branch']->id)->assertForbidden();

        $owner = User::factory()->create();
        $desk['clinic']->users()->attach($owner->id, ['status' => 'active']);
        $desk['branch']->users()->attach($owner->id, ['status' => 'active']);
        DB::table('branch_user_role')->insert(['branch_id' => $desk['branch']->id, 'user_id' => $owner->id,
            'role_id' => Role::findOrCreate('Super Admin', 'web')->id, 'created_at' => now(), 'updated_at' => now()]);
        $owner->assignRole('Super Admin');
        $this->enterAs(['user' => $owner] + $desk);
        $oldKey = $desk['branch']->public_booking_key;

        Livewire::test(AppointmentsComponent::class)->set('activeFilter', 'settings')
            ->assertSee('/book/clear-sight')
            ->call('toggleOnlineBooking', $desk['branch']->id)
            ->call('newBookingKey', $desk['branch']->id)
            ->assertSee('Online requests');

        $branch = $desk['branch']->fresh();
        $this->assertTrue($branch->online_booking_enabled);
        $this->assertNotSame($oldKey, $branch->public_booking_key);
    }
}
