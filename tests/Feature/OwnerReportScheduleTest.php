<?php

namespace Tests\Feature;

use App\Livewire\Admin\OwnerEmailsComponent;
use App\Mail\OwnerSummaryMail;
use App\Models\Clinic;
use App\Models\ClinicSubscription;
use App\Models\OwnerEmail;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\OwnerSummaryService;
use App\Support\Feature;
use App\Support\OwnerReportSchedule;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\Concerns\GivesClinicsAccess;
use Tests\TestCase;

/** The owner picks when each sales summary email goes: 8 AM–7 PM, same day or next. */
class OwnerReportScheduleTest extends TestCase
{
    use GivesClinicsAccess, RefreshDatabase;

    private function clinic(array $features = ['clinical', Feature::DAILY_SUMMARY, Feature::WEEKLY_SUMMARY, Feature::MONTHLY_SUMMARY]): array
    {
        config()->set('tenancy.enabled', true);
        $clinic = Clinic::create(['name' => 'Bright Eyes', 'slug' => 'bright-eyes', 'status' => 'active', 'deployment_mode' => 'hosted',
            'billing_email' => 'owner@brighteyes.test', 'default_timezone' => 'Africa/Accra', 'default_currency' => 'GHS']);
        $plan = SubscriptionPlan::create(['name' => 'Plan', 'code' => 'plan-' . uniqid(), 'features' => $features, 'base_price' => 0, 'billing_interval' => 'monthly']);
        ClinicSubscription::create(['clinic_id' => $clinic->id, 'subscription_plan_id' => $plan->id, 'status' => 'active', 'billing_interval' => 'monthly',
            'feature_snapshot' => $features, 'current_period_starts_at' => now()->subDay(), 'current_period_ends_at' => now()->addMonth()]);
        $main = $clinic->branches()->create(['code' => 'MAIN', 'name' => 'Osu', 'is_default' => true, 'is_active' => true]);
        $clinic->branches()->create(['code' => 'KAS', 'name' => 'Kasoa', 'is_default' => false, 'is_active' => true]);
        $admin = User::factory()->create();
        $admin->assignRole(Role::firstOrCreate(['name' => 'Super Admin', 'guard_name' => 'web']));
        $clinic->users()->attach($admin->id, ['status' => 'active', 'is_default' => true, 'clinic_role' => 'Super Admin']);
        $main->users()->attach($admin->id, ['status' => 'active', 'is_default' => true]);

        return [$clinic, $main, $admin];
    }

    private function at(string $time): Carbon
    {
        return Carbon::parse($time, 'Africa/Accra');
    }

    private function schedule(Clinic $clinic, array $settings, string $changedAt = '2026-09-01 00:00:00'): void
    {
        $clinic->forceFill(['owner_report_schedule' => OwnerReportSchedule::normalise($settings, $this->at($changedAt))])->save();
    }

    public function test_same_day_daily_summary_goes_at_the_chosen_hour_for_that_day(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['hour' => 18, 'timing' => 'same'], 'weekly' => ['on' => false], 'monthly' => ['on' => false]]);
        $summaries = app(OwnerSummaryService::class);

        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-29 17:59')));
        $this->assertSame(['daily' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-29 18:00')));

        $this->assertStringContainsString('Tue 29 Sep 2026', OwnerEmail::where('kind', 'summary_daily')->sole()->subject);
    }

    public function test_next_day_summary_at_eight_covers_the_day_before(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['hour' => 8, 'timing' => 'next'], 'weekly' => ['on' => false], 'monthly' => ['on' => false]]);

        $this->assertSame(['daily' => 'sent'], app(OwnerSummaryService::class)->sendDue($clinic, $this->at('2026-09-29 08:05')));
        $this->assertStringContainsString('Mon 28 Sep 2026', OwnerEmail::where('kind', 'summary_daily')->sole()->subject);
    }

    public function test_same_day_weekly_goes_on_sunday_and_monthly_on_the_last_day(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['on' => false], 'weekly' => ['hour' => 17, 'timing' => 'same'], 'monthly' => ['hour' => 19, 'timing' => 'same']]);
        $summaries = app(OwnerSummaryService::class);

        // Monday 28 September: neither is due (default timing would have sent weekly today).
        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-28 18:00')));
        // Wednesday 30 September, 7 PM: the last day of the month, for September.
        $this->assertSame(['monthly' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-30 19:00')));
        // Sunday 4 October: this week, Mon 28 Sep – Sun 4 Oct.
        $this->assertSame(['weekly' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-10-04 18:00')));

        $this->assertStringContainsString('September 2026', OwnerEmail::where('kind', 'summary_monthly')->sole()->subject);
        $this->assertStringContainsString('28 Sep – 4 Oct 2026', OwnerEmail::where('kind', 'summary_weekly')->sole()->subject);
    }

    public function test_a_seven_pm_summary_missed_overnight_goes_on_the_first_morning_run_only(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['hour' => 19, 'timing' => 'same'], 'weekly' => ['on' => false], 'monthly' => ['on' => false]]);
        $summaries = app(OwnerSummaryService::class);

        // Hosted day hours end at 18:00: the next run is 07:00, which catches up Tuesday's.
        $this->assertSame(['daily' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-30 07:00')));
        $this->assertStringContainsString('Tue 29 Sep 2026', OwnerEmail::where('kind', 'summary_daily')->sole()->subject);
        // Later that day it is no longer caught up again (and not sent twice).
        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-30 12:00')));
    }

    public function test_changing_the_hour_does_not_send_a_summary_that_was_due_before_the_change(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['hour' => 9], 'weekly' => ['on' => false], 'monthly' => ['on' => false]], '2026-09-29 12:00');

        $this->assertSame([], app(OwnerSummaryService::class)->sendDue($clinic, $this->at('2026-09-29 12:30')));
        $this->assertSame(['daily' => 'sent'], app(OwnerSummaryService::class)->sendDue($clinic, $this->at('2026-09-30 09:00')));
    }

    public function test_a_switched_off_summary_is_not_sent(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic();
        $this->schedule($clinic, ['daily' => ['on' => false]]);

        $this->assertSame([], app(OwnerSummaryService::class)->sendDue($clinic, $this->at('2026-09-29 12:00')));
        Mail::assertNothingSent();
    }

    public function test_hours_are_kept_between_eight_and_seven(): void
    {
        $saved = OwnerReportSchedule::normalise(['daily' => ['hour' => 6, 'timing' => 'whenever'], 'weekly' => ['hour' => 22]]);

        $this->assertSame(['on' => true, 'hour' => 8, 'timing' => 'next'], $saved['daily']);
        $this->assertSame(19, $saved['weekly']['hour']);
    }

    public function test_owner_sets_the_times_on_the_owner_emails_page(): void
    {
        [$clinic, $main, $admin] = $this->clinic(['clinical', Feature::DAILY_SUMMARY]);
        $this->actingAs($admin);
        app(TenantContext::class)->set($admin, $clinic, $main, [$main->id]);

        Livewire::test(OwnerEmailsComponent::class)
            ->assertSee('Every day at 10 AM, for the day before')
            ->set('schedule.daily.hour', '20')->call('saveSchedule')->assertHasErrors('schedule.daily.hour')
            ->set('schedule.daily.hour', '18')->set('schedule.daily.timing', 'same')->call('saveSchedule')->assertHasNoErrors()
            ->assertSee('Every day at 6 PM, for that day');

        $this->assertSame(['on' => true, 'hour' => 18, 'timing' => 'same'], OwnerReportSchedule::for($clinic->fresh(), 'daily'));
        Livewire::test(OwnerEmailsComponent::class, ['optical' => true])->assertSee('Every day at 6 PM, for that day');
    }

    private function clinicWithout(): array
    {
        return $this->clinic(['clinical', Feature::DAILY_SUMMARY, Feature::CLINIC_TIERS_CHOSEN]);
    }

    private const WITH_CASH_BOOK = ['clinical', Feature::DAILY_SUMMARY, Feature::CASH_BOOK];

    private function closeDay(Clinic $clinic, string $branch, string $date): void
    {
        \Illuminate\Support\Facades\DB::table('day_closes')->insert(['clinic_id' => $clinic->id, 'branch_id' => $clinic->branches()->where('name', $branch)->value('id'),
            'business_date' => $date, 'status' => 'closed', 'methods' => '[]', 'cashiers' => '[]', 'closed_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    }

    private function waitForClose(Clinic $clinic, int $hour = 18): void
    {
        $this->schedule($clinic, ['daily' => ['hour' => $hour, 'timing' => 'closed'], 'weekly' => ['on' => false], 'monthly' => ['on' => false]]);
    }

    public function test_summary_goes_as_soon_as_every_branch_has_closed_the_day(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic(self::WITH_CASH_BOOK);
        $this->waitForClose($clinic);
        $summaries = app(OwnerSummaryService::class);

        $this->closeDay($clinic, 'Osu', '2026-09-29');
        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-29 16:00')));
        $this->closeDay($clinic, 'Kasoa', '2026-09-29');
        $this->assertSame(['daily' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-29 16:30')));
        // Not again at the latest time.
        $summaries->sendDue($clinic, $this->at('2026-09-29 18:00'));

        Mail::assertSent(OwnerSummaryMail::class, 1);
        Mail::assertSent(OwnerSummaryMail::class, fn (OwnerSummaryMail $mail) => $mail->summary['label'] === 'Tue 29 Sep 2026'
            && $mail->summary['dayClosed'] === ['waited' => true, 'notClosed' => []]
            && str_contains($mail->render(), 'Every branch has closed the day at the till.'));
    }

    public function test_at_the_latest_time_the_summary_goes_and_names_branches_not_closed(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic(self::WITH_CASH_BOOK);
        $this->waitForClose($clinic);
        $this->closeDay($clinic, 'Osu', '2026-09-29');
        $this->closeDay($clinic, 'Kasoa', '2026-09-28'); // yesterday's close does not count

        $this->assertSame(['daily' => 'sent'], app(OwnerSummaryService::class)->sendDue($clinic, $this->at('2026-09-29 18:00')));
        Mail::assertSent(OwnerSummaryMail::class, fn (OwnerSummaryMail $mail) => $mail->summary['dayClosed']['notClosed'] === ['Kasoa']
            && str_contains($mail->render(), 'Not closed at the till yet'));
    }

    public function test_a_close_before_eight_waits_until_eight(): void
    {
        Mail::fake();
        [$clinic] = $this->clinic(self::WITH_CASH_BOOK);
        $this->waitForClose($clinic);
        $this->closeDay($clinic, 'Osu', '2026-09-29');
        $this->closeDay($clinic, 'Kasoa', '2026-09-29');
        $summaries = app(OwnerSummaryService::class);

        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-29 07:30')));
        $this->assertSame(['daily' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-29 08:00')));
    }

    public function test_closing_the_last_branch_at_the_till_sends_the_summary(): void
    {
        Mail::fake();
        [$clinic, $main, $admin] = $this->clinic(self::WITH_CASH_BOOK);
        $this->waitForClose($clinic);
        $this->travelTo($this->at('2026-09-29 16:00'));
        $this->closeDay($clinic, 'Kasoa', '2026-09-29');
        $this->actingAs($admin);
        app(TenantContext::class)->set($admin, $clinic, $main, [$main->id]);

        app(\App\Services\Finance\DayCloseService::class)->close(today(), ['cash' => 0]);

        Mail::assertSent(OwnerSummaryMail::class, fn (OwnerSummaryMail $mail) => $mail->summary['dayClosed']['notClosed'] === []);
    }

    public function test_without_the_cash_book_it_goes_at_the_hour_like_same_day(): void
    {
        Mail::fake();
        // A plan chosen since the tiers, without the cash book.
        [$clinic] = $this->clinic(['clinical', Feature::DAILY_SUMMARY, Feature::CLINIC_TIERS_CHOSEN]);
        $this->waitForClose($clinic);
        $summaries = app(OwnerSummaryService::class);

        $this->assertSame([], $summaries->sendDue($clinic, $this->at('2026-09-29 17:00')));
        $this->assertSame(['daily' => 'sent'], $summaries->sendDue($clinic, $this->at('2026-09-29 18:00')));
        Mail::assertSent(OwnerSummaryMail::class, fn (OwnerSummaryMail $mail) => ! isset($mail->summary['dayClosed']));
    }

    public function test_only_the_daily_summary_can_wait_for_the_day_close(): void
    {
        $saved = OwnerReportSchedule::normalise(['daily' => ['timing' => 'closed'], 'weekly' => ['timing' => 'closed']]);

        $this->assertSame(['closed', 'next'], [$saved['daily']['timing'], $saved['weekly']['timing']]);
    }

    public function test_the_day_close_choice_shows_only_with_the_cash_book(): void
    {

        [$clinic, $main, $admin] = $this->clinic(self::WITH_CASH_BOOK);
        $this->actingAs($admin);
        app(TenantContext::class)->set($admin, $clinic, $main, [$main->id]);

        Livewire::test(OwnerEmailsComponent::class)->assertSee('When the day is closed')
            ->set('schedule.daily.timing', 'closed')->call('saveSchedule')->assertHasNoErrors()
            ->assertSee('As soon as every branch has closed the day at the till, and at 10 AM at the latest');
        $this->assertSame('closed', OwnerReportSchedule::for($clinic->fresh(), 'daily')['timing']);
    }

    public function test_the_day_close_choice_is_hidden_without_the_cash_book(): void
    {
        [$clinic, $main, $admin] = $this->clinicWithout();
        $this->actingAs($admin);
        app(TenantContext::class)->set($admin, $clinic, $main, [$main->id]);

        Livewire::test(OwnerEmailsComponent::class)->assertSee('Same day')->assertDontSee('When the day is closed');
    }
}
