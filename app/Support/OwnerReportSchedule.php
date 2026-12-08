<?php

namespace App\Support;

use App\Models\Clinic;
use Illuminate\Support\Carbon;

/**
 * When the clinic owner gets each sales summary email, set by the owner under Settings → Owner
 * Emails. Per summary (daily, weekly, monthly): on or off, the hour (8 AM to 7 PM clinic time)
 * and the timing:
 *  - "next": the day after the period ends: daily for yesterday, Monday for last week, the 1st
 *    for last month (the old timing, and the default at 10 AM);
 *  - "same": on the period's last day: daily for today, Sunday for this week, the last day of
 *    the month for this month (figures up to the time it is sent);
 *  - "closed" (daily only, with the cash book): for today, as soon as every active branch has
 *    closed its day at the till, and at the chosen hour at the latest (naming the branches that
 *    had not closed). Never before 8 AM.
 * The plan still decides which summaries the clinic gets at all.
 */
class OwnerReportSchedule
{
    public const FIRST_HOUR = 8;
    public const LAST_HOUR = 19;
    public const DEFAULT_HOUR = 10;

    public const PERIODS = ['daily', 'weekly', 'monthly'];
    public const TIMINGS = ['next', 'same', 'closed'];

    /** @return array{on: bool, hour: int, timing: string} */
    public static function for(Clinic $clinic, string $period): array
    {
        return self::all($clinic)[$period];
    }

    /** @return array<string, array{on: bool, hour: int, timing: string}> */
    public static function all(Clinic $clinic): array
    {
        $saved = (array) ($clinic->owner_report_schedule ?? []);
        $out = [];
        foreach (self::PERIODS as $period) {
            $out[$period] = self::clean((array) ($saved[$period] ?? []), $period);
        }

        return $out;
    }

    /** Validated settings, ready to save, stamped with when they changed (no catch-up before that). */
    public static function normalise(array $input, ?Carbon $now = null): array
    {
        $out = [];
        foreach (self::PERIODS as $period) {
            $out[$period] = self::clean((array) ($input[$period] ?? []), $period);
        }
        $out['changed_at'] = ($now ?? Carbon::now())->utc()->toIso8601String();

        return $out;
    }

    /** When the settings were last saved, or null for never (the defaults). */
    public static function changedAt(Clinic $clinic): ?Carbon
    {
        $at = $clinic->owner_report_schedule['changed_at'] ?? null;

        return $at ? Carbon::parse($at) : null;
    }

    /**
     * The latest send time at or before $local for this summary: a clinic-time moment.
     * Daily: every day; weekly: Monday (next) or Sunday (same); monthly: the 1st (next) or the
     * month's last day (same).
     */
    public static function lastSendTime(string $period, array $setting, Carbon $local): Carbon
    {
        $day = Carbon::parse($local->toDateString(), $local->getTimezone())->setTime($setting['hour'], 0);
        for ($i = 0; $i < 62; $i++) {
            $candidate = $day->copy()->subDays($i);
            if ($candidate->lte($local) && self::isSendDay($period, $setting['timing'], $candidate)) {
                return $candidate;
            }
        }

        return $day->copy()->subYears(1); // not reached
    }

    /**
     * Active branches that have not closed $date at the till (names), counting as eachBranch
     * does: every active branch hosted, the one branch offline.
     *
     * @return string[]
     */
    public static function branchesNotClosed(Clinic $clinic, Carbon $date): array
    {
        $branches = $clinic->branches()->where('is_active', true)->orderByDesc('is_default')->orderBy('name')->get(['id', 'name']);
        if (! config('tenancy.enabled')) $branches = $branches->take(1);
        $closed = \App\Models\DayClose::withoutGlobalScopes()->where('clinic_id', $clinic->id)
            ->whereDate('business_date', $date->toDateString())->where('status', \App\Models\DayClose::CLOSED)
            ->pluck('branch_id')->map(fn ($id) => (int) $id)->all();

        return $branches->reject(fn ($branch) => in_array((int) $branch->id, $closed, true))->pluck('name')->values()->all();
    }

    /** The days a summary sent on $sendDay covers: [first day, last day], clinic-time dates. */
    public static function covers(string $period, string $timing, Carbon $sendDay): array
    {
        $day = Carbon::parse($sendDay->toDateString(), $sendDay->getTimezone());
        if ($timing === 'next') {
            return \App\Services\OwnerSummaryService::period($period, $day);
        }

        return match ($period) {
            'weekly' => [$day->copy()->startOfWeek(), $day->copy()],
            'monthly' => [$day->copy()->startOfMonth(), $day->copy()],
            default => [$day->copy(), $day->copy()],
        };
    }

    /** Plain words for the settings page, e.g. "Every day at 6 PM, for that day". */
    public static function describe(string $period, array $setting): string
    {
        $at = Carbon::today()->setTime($setting['hour'], 0)->format('g A');
        $same = $setting['timing'] !== 'next';
        if ($setting['timing'] === 'closed') {
            return "As soon as every branch has closed the day at the till, and at {$at} at the latest, for that day";
        }

        return match ($period) {
            'weekly' => ($same ? 'Sunday' : 'Monday') . " at {$at}, for " . ($same ? 'that week (Mon–Sun)' : 'the week before'),
            'monthly' => ($same ? 'The last day of the month' : 'The 1st') . " at {$at}, for " . ($same ? 'that month' : 'the month before'),
            default => "Every day at {$at}, for " . ($same ? 'that day' : 'the day before'),
        };
    }

    /** @return array<int, string> hour => label, 8 AM to 7 PM */
    public static function hourOptions(): array
    {
        $out = [];
        foreach (range(self::FIRST_HOUR, self::LAST_HOUR) as $hour) {
            $out[$hour] = Carbon::today()->setTime($hour, 0)->format('g:i A');
        }

        return $out;
    }

    private static function isSendDay(string $period, string $timing, Carbon $day): bool
    {
        $same = $timing !== 'next';

        return match ($period) {
            'weekly' => $same ? $day->dayOfWeek === Carbon::SUNDAY : $day->isMonday(),
            'monthly' => $same ? $day->day === $day->daysInMonth : $day->day === 1,
            default => true,
        };
    }

    /** @return array{on: bool, hour: int, timing: string} */
    private static function clean(array $setting, string $period): array
    {
        $hour = (int) ($setting['hour'] ?? self::DEFAULT_HOUR);
        $timing = in_array($setting['timing'] ?? null, self::TIMINGS, true) ? $setting['timing'] : 'next';
        // Only the daily summary waits for the day close; a week or month is not closed at the till.
        if ($timing === 'closed' && $period !== 'daily') $timing = 'next';

        return [
            'on' => (bool) ($setting['on'] ?? true),
            'hour' => max(self::FIRST_HOUR, min(self::LAST_HOUR, $hour)),
            'timing' => $timing,
        ];
    }
}
