<?php

namespace Tests\Feature;

use App\Jobs\RunSmsBroadcast;
use App\Jobs\SendSmsMessage;
use App\Livewire\Admin\BroadcastComponent;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\SmsBroadcast;
use App\Models\SmsLog;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Messaging\SmsBroadcastRunner;
use App\Services\Messaging\SmsCreditService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Communications → Broadcast sends in batches with its progress kept, so a list of 20,000 patients
 * no longer dies with the page request (Advanced Eye Care, 15 Dec 2026: 1,147 of 20,570 then stopped).
 * A number that already got the same text is skipped, so sending again only reaches the rest.
 */
class SmsBroadcastRunTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('tenancy.enabled', true);
        $clinic = Clinic::create(['name' => 'Bright Eyes', 'slug' => 'bright-eyes-'.uniqid(), 'status' => 'active', 'deployment_mode' => 'hosted']);
        $features = ['clinical', '*'];
        $plan = SubscriptionPlan::create(['name' => 'Plan', 'code' => 'plan-'.uniqid(), 'features' => $features, 'base_price' => 0, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active', 'billing_interval' => 'monthly',
            'feature_snapshot' => $features, 'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth()]);
        $branch = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
        $this->user = User::factory()->create();
        $role = Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']);
        $this->user->assignRole($role);
        $clinic->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        $branch->users()->attach($this->user->id, ['status' => 'active', 'is_default' => true]);
        \Illuminate\Support\Facades\DB::table('branch_user_role')->insert(['branch_id' => $branch->id, 'user_id' => $this->user->id, 'role_id' => $role->id]);
        $this->actingAs($this->user);
        app(TenantContext::class)->set($this->user, $clinic, $branch, [$branch->id]);

        config(['services.eazisms' => ['url' => 'https://platform.test/sms', 'key' => 'platform-key', 'default_sender' => 'EYEPLATFORM']]);
        $this->app->instance(\App\Services\Messaging\SmsDriver::class, new class implements \App\Services\Messaging\SmsDriver {
            public function send(\App\Services\Messaging\SmsCredentials $credentials, string $to, string $message): array { return ['success' => true, 'message_id' => 'm1']; }
            public function balance(\App\Services\Messaging\SmsCredentials $credentials): array { return ['success' => true, 'response' => ['balance' => 1]]; }
        });
        Setting::getSettings()->update(['sms_enabled' => true]);
    }

    protected function credits(int $credits): void
    {
        app(SmsCreditService::class)->add(app(TenantContext::class)->clinicId(), $credits, 'grant', ['note' => 'Test credits']);
    }

    private function patient(string $name, string $contact): Patient
    {
        return Patient::createWithGeneratedPxNumber(['user_id' => $this->user->id, 'name' => $name, 'contact' => $contact, 'gender' => 'Female']);
    }

    /** As a hosted clinic with a managed queue: messages and batches go to the (faked) queue. */
    private function withQueue(): void
    {
        config(['queue.default' => 'database', 'queue.managed' => true]);
        Queue::fake();
    }

    public function test_sending_again_skips_numbers_that_already_got_the_same_text_and_shared_phones(): void
    {
        $this->credits(100);
        $this->patient('Ama', '0241100001');
        $this->patient('Kofi', '0241100001');   // same family phone
        $this->patient('Esi', '0241100002');    // got it in the first, cut-off run
        $this->patient('Yaw', '0241100003');
        $this->patient('Abena', '0241100004');
        $text = 'Xmas deals at [BRANCH]. Buy 1 get 1 free.';
        SmsLog::create(['template_key' => 'custom_broadcast', 'channel' => 'sms', 'recipient' => '233241100002',
            'message' => 'Xmas deals at Main. Buy 1 get 1 free.', 'status' => 'sent', 'success' => true, 'segments' => 1]);

        $page = Livewire::test(BroadcastComponent::class)->set('message', $text);
        // The cost card already leaves out the number that got it, so no false "credits short".
        $cost = $page->instance()->costSummary();
        $this->assertSame([5, 1, 4], [$cost['recipients'], $cost['alreadyHad'], $cost['total']]);
        $page->assertSee('Already got it (skipped)');
        $page->call('prepareBroadcast')
            ->assertSet('broadcastRecipientCount', 5)->assertSet('broadcastAlreadyHad', 1)->assertSet('broadcastCreditsNeeded', 4)
            ->assertSee('already got this same message');
        $page->call('sendCustomBroadcast');

        $broadcast = SmsBroadcast::sole();
        $this->assertSame(['finished', 5, 3, 2, 0], [$broadcast->status, $broadcast->total, $broadcast->sent, $broadcast->already_had, $broadcast->failed]);
        $this->assertSame(['233241100001', '233241100002', '233241100003', '233241100004'],
            SmsLog::where('template_key', 'custom_broadcast')->orderBy('recipient')->pluck('recipient')->all());
        $page->assertSee('Last broadcast finished')->assertSee('already had it');

        // Pressing send again with the same text reaches nobody twice.
        $page->call('prepareBroadcast')->assertSet('broadcastAlreadyHad', 5)->call('sendCustomBroadcast');
        $this->assertSame(4, SmsLog::where('template_key', 'custom_broadcast')->count());
    }

    public function test_batches_carry_on_from_the_last_patient_and_only_one_send_runs_at_a_time(): void
    {
        $this->credits(100);
        foreach (range(1, 5) as $i) $this->patient("P{$i}", '024110000' . $i);
        $runner = app(SmsBroadcastRunner::class);
        $broadcast = $runner->start('Hello [NAME]', null, 'all', null, $this->user->id);

        $runner->runBatch($broadcast, 2);
        $this->assertSame([2, 'running'], [$broadcast->sent, $broadcast->status]);
        Livewire::test(BroadcastComponent::class)->assertSee('Broadcast sending')->assertSee('2 of 5')
            ->set('message', 'Another one')->call('prepareBroadcast')->assertHasErrors('message');

        $runner->runBatch($broadcast, 2);
        $runner->runBatch($broadcast, 2);
        $this->assertSame([5, 'finished'], [$broadcast->sent, $broadcast->status]);
        $this->assertSame(5, SmsLog::where('template_key', 'custom_broadcast')->distinct()->count('recipient'));
    }

    public function test_running_out_of_credits_stops_the_send_and_resume_sends_only_the_rest(): void
    {
        $this->credits(2);
        foreach (range(1, 4) as $i) $this->patient("P{$i}", '024110000' . $i);

        $page = Livewire::test(BroadcastComponent::class)->set('message', 'Screening day on Saturday.')
            ->call('prepareBroadcast')->call('sendCustomBroadcast');
        $broadcast = SmsBroadcast::sole();
        $this->assertSame(['stopped', 2, 0], [$broadcast->status, $broadcast->sent, $broadcast->failed]);
        $this->assertStringContainsString('No SMS credits left', $broadcast->stop_reason);
        $page->assertSee('stopped part-way')->assertSee('2 still to send');

        $this->credits(5);
        $page->call('resumeBroadcast', $broadcast->id);
        $broadcast->refresh();
        $this->assertSame(['finished', 4, 0], [$broadcast->status, $broadcast->sent, $broadcast->failed]);
        $this->assertSame(4, SmsLog::where('template_key', 'custom_broadcast')->where('status', 'sent')->count());
    }

    /** 15 Dec 2026: "020 511 7799 ::: +233 24 481 2971 ::: +233 26 771 7174" stopped Advanced Eye Care's send at 1,414. */
    public function test_a_patient_with_several_numbers_or_a_bad_number_does_not_stop_the_send(): void
    {
        $this->credits(100);
        $this->patient('Ama', '0241100001');
        $this->patient('Ekua Team', '020 511 7799 ::: +233 24 481 2971 ::: +233 26 771 7174');
        $this->patient('Garbage', '1234567890123456789012345678901234567890');
        $this->patient('Yaw', '0241100003');
        $runner = app(SmsBroadcastRunner::class);
        $broadcast = $runner->start('Season greetings.', null, 'all', null, $this->user->id);
        $runner->runBatch($broadcast, 40);

        $this->assertSame(['finished', 3, 1], [$broadcast->status, $broadcast->sent, $broadcast->failed]);
        $this->assertTrue(SmsLog::where('recipient', '233205117799')->where('status', 'sent')->exists());
        $this->assertSame('Not a valid phone number.', SmsLog::where('status', 'failed')->value('error'));
    }

    public function test_hosted_send_returns_at_once_and_runs_in_queued_batches(): void
    {
        $this->credits(100);
        $this->withQueue();
        foreach (range(1, 3) as $i) $this->patient("P{$i}", '024110000' . $i);

        Livewire::test(BroadcastComponent::class)->set('message', 'Happy holidays [NAME]')->call('prepareBroadcast')->call('sendCustomBroadcast');
        $this->assertSame(0, SmsLog::count(), 'the page request itself sends nothing');
        Queue::assertPushed(RunSmsBroadcast::class, 1);

        (new RunSmsBroadcast(SmsBroadcast::sole()->id))->handle(app(SmsBroadcastRunner::class));
        $this->assertSame('finished', SmsBroadcast::sole()->status);
        Queue::assertPushed(SendSmsMessage::class, 3);
        Queue::assertPushed(RunSmsBroadcast::class, 1);
    }

    public function test_a_lost_batch_is_picked_up_again_by_the_stuck_sms_check(): void
    {
        $this->credits(100);
        $this->withQueue();
        $this->patient('Ama', '0241100001');
        $broadcast = SmsBroadcast::create(['message' => 'Hello', 'audience' => 'all', 'status' => 'running', 'total' => 1]);
        SmsBroadcast::whereKey($broadcast->id)->update(['updated_at' => now()->subMinutes(10)]);

        $this->artisan('sms:send-stuck')->assertSuccessful();
        Queue::assertPushed(RunSmsBroadcast::class, fn ($job) => $job->broadcastId === $broadcast->id);
    }
}
