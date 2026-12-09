<?php

namespace Tests\Feature;

use App\Livewire\POSComponent;
use App\Models\{Category, Clinic, ClinicSubscription, Insurer, Patient, Product, Sales, Setting, SmsLog, SmsTemplate, SubscriptionPlan, User};
use App\Services\Messaging\{FollowUpSms, SmsCreditService, SmsCredentials, SmsDriver, ThankYouSms};
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** "Thank you for visiting" SMS straight after a till sale, once per patient a day, owner rules for part-paid and insured bills. */
class ThankYouSmsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private Patient $patient;
    public array $sent = [];
    private ?Product $drops = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['tenancy.enabled' => true, 'services.eazisms' => ['url' => 'https://platform.test/sms', 'key' => 'key', 'default_sender' => 'EYEPLATFORM']]);
        $test = $this;
        $this->app->instance(SmsDriver::class, new class($test) implements SmsDriver {
            public function __construct(private $test) {}
            public function send(SmsCredentials $credentials, string $to, string $message): array { $this->test->sent[] = $message; return ['success' => true, 'message_id' => 'msg']; }
            public function balance(SmsCredentials $credentials): array { return ['success' => true, 'response' => ['balance' => 99]]; }
        });

        $this->travelTo(Carbon::parse('2026-10-01 10:00:00', 'UTC'));
        $this->user = User::factory()->create();
        $this->user->assignRole(Role::firstOrCreate(['name' => 'Cashier', 'guard_name' => 'web']));
        $clinic = Clinic::create(['name' => 'Thanks Clinic', 'slug' => 'thanks-clinic', 'deployment_mode' => 'hosted', 'default_timezone' => 'Africa/Accra']);
        $branch = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $clinic->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $plan = SubscriptionPlan::create(['name' => 'Plan', 'code' => 'plan', 'included_branches' => 1, 'included_users' => 5,
            'storage_limit_mb' => 100, 'features' => ['*'], 'base_price' => 10, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active',
            'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth()]);
        app(TenantContext::class)->set($this->user, $clinic, $branch, [$branch->id]);
        $this->actingAs($this->user);
        Setting::getSettings()->update(['sms_enabled' => true, 'visit_receipts_enabled' => false, 'clinic_name' => 'Thanks Clinic']);
        app(SmsCreditService::class)->add($clinic->id, 100, 'grant', ['note' => 'Test credits']);
        SmsTemplate::ensureDefaults();

        $this->patient = Patient::createWithGeneratedPxNumber(['user_id' => $this->user->id, 'name' => 'Ama', 'contact' => '0241112222', 'gender' => 'Female']);
    }

    public function test_off_until_the_clinic_switches_it_on_then_one_per_patient_a_day(): void
    {
        $this->checkout();
        $this->assertSame(0, $this->thanks());

        $this->switchOn();
        $this->checkout();
        $this->checkout();
        $this->assertSame(1, $this->thanks());
        $this->assertStringContainsString('Hello Ama, thank you for visiting Thanks Clinic', $this->lastThanks());

        $this->travelTo(Carbon::parse('2026-10-02 10:00:00', 'UTC'));
        $this->checkout();
        $this->assertSame(2, $this->thanks());
    }

    public function test_part_paid_bills_follow_the_owner_switch_and_unpaid_bills_never_get_it(): void
    {
        $this->switchOn();
        $this->assertFalse($this->send($this->sale(100, 0, 'unpaid')));

        Setting::getSettings()->update(['thank_you_sms_part_paid' => false]);
        $this->assertFalse($this->send($this->sale(100, 40, 'partial')));

        Setting::getSettings()->update(['thank_you_sms_part_paid' => true]);
        $this->assertTrue($this->send($this->sale(100, 40, 'partial')));
    }

    public function test_insurance_patients_follow_the_owner_switch(): void
    {
        $this->switchOn();
        $insurer = Insurer::create(['name' => 'Ace Medical', 'scheme_type' => 'Private', 'active' => true]);
        Setting::getSettings()->update(['thank_you_sms_insured' => false]);

        $this->assertFalse($this->send($this->sale(100, 30, 'paid', ['insurer_id' => $insurer->id, 'insurer_amount' => 70])));
        $this->assertTrue($this->send($this->sale(100, 100, 'paid')));

        $this->travelTo(Carbon::parse('2026-10-02 10:00:00', 'UTC'));
        Setting::getSettings()->update(['thank_you_sms_insured' => true]);
        $this->assertTrue($this->send($this->sale(100, 30, 'paid', ['insurer_id' => $insurer->id, 'insurer_amount' => 70])));
    }

    public function test_next_visit_date_is_filled_or_its_sentence_left_out(): void
    {
        $this->switchOn('Hello [NAME], thank you for visiting [CLINIC]. Your next eye exam is due on [NEXT_VISIT]. See you soon!');

        $this->assertSame('Hello Ama, thank you for visiting Thanks Clinic. See you soon!', ThankYouSms::messageFor($this->patient));

        $this->patient->forceFill(['next_exam_due_on' => '2027-03-09'])->save();
        $this->assertSame('Hello Ama, thank you for visiting Thanks Clinic. Your next eye exam is due on Tue 9 Mar 2027. See you soon!',
            ThankYouSms::messageFor($this->patient->fresh()));
    }

    public function test_a_thank_you_with_the_review_link_counts_as_the_feedback_request(): void
    {
        Setting::getSettings()->update(['review_link' => 'https://g.page/r/thanks']);
        $asked = fn () => (new \ReflectionMethod(FollowUpSms::class, 'askedForFeedbackRecently'))->invoke(app(FollowUpSms::class), $this->patient->id);

        $this->switchOn();
        $this->assertTrue($this->send($this->sale(100, 100, 'paid')));
        $this->assertFalse($asked(), 'a thank-you without the link does not count');

        SmsLog::query()->delete();
        $this->switchOn('Thank you [NAME]! Tell us how we did: [REVIEW_LINK]');
        $this->assertTrue($this->send($this->sale(100, 100, 'paid')));
        $this->assertStringContainsString('https://g.page/r/thanks', $this->lastThanks());
        $this->assertTrue($asked());
    }

    public function test_receipt_settings_save_the_two_switches(): void
    {
        $this->user->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        Livewire::test(\App\Livewire\Admin\ReceiptSettingsComponent::class)
            ->assertSet('thank_you_sms_part_paid', true)
            ->assertSet('thank_you_sms_insured', true)
            ->set('thank_you_sms_part_paid', false)
            ->set('thank_you_sms_insured', false)
            ->call('save')
            ->assertHasNoErrors()
            ->assertSee('Thank you for visiting');

        $settings = Setting::getSettings()->fresh();
        $this->assertFalse((bool) $settings->thank_you_sms_part_paid);
        $this->assertFalse((bool) $settings->thank_you_sms_insured);
    }

    private function switchOn(?string $message = null): void
    {
        SmsTemplate::where('key', ThankYouSms::KEY)->update(array_filter(['is_enabled' => true, 'message' => $message]));
    }

    private function checkout(): void
    {
        $drops = $this->drops ??= Product::factory()->create(['user_id' => $this->user->id, 'selling_price' => 50, 'cost_price' => 10, 'quantity' => 50,
            'category_id' => Category::create(['user_id' => $this->user->id, 'name' => 'Drugs', 'type' => 'drug'])->id]);

        Livewire::test(POSComponent::class)
            ->call('selectPatient', $this->patient->id)
            ->set('cart', [$drops->id => ['product_id' => $drops->id, 'quantity' => 1]])
            ->set('payments', [['method' => 'cash', 'amount' => 50]])
            ->call('checkout');
    }

    private function sale(float $total, float $paid, string $status, array $extra = []): Sales
    {
        return Sales::create($extra + ['user_id' => $this->user->id, 'patient_id' => $this->patient->id,
            'transaction_id' => 'TX-' . uniqid(), 'total_amount' => $total, 'amount_paid' => $paid, 'payment_status' => $status]);
    }

    private function send(Sales $sale): bool
    {
        return app(ThankYouSms::class)->afterSale($sale);
    }

    private function thanks(): int
    {
        return SmsLog::where('template_key', ThankYouSms::KEY)->count();
    }

    private function lastThanks(): string
    {
        return (string) SmsLog::where('template_key', ThankYouSms::KEY)->latest('id')->value('message');
    }
}
