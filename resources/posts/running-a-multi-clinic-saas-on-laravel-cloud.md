**Ad: Laravel gave me $100 in Cloud credits for writing this post, but the views are my own.**

I'm an optometrist in Ghana. Most days I'm in a consulting room, checking eyes and writing prescriptions. Around that, I write the software that eye clinics and opticals use to run their day: patient records, consultations, optical orders, stock and payments.

I never set out to be a developer, and I never wanted to be a sysadmin.

For years my software lived offline, installed on a computer in each clinic. Going online meant choosing a host, and I didn't know which hosting provider suited Laravel best. Network delays made hosted apps feel unreliable. And I didn't want to spend my time maintaining a server.

Offline had its own cost, though. Every fix had to be repeated on every clinic's computer. When I upgraded to Laravel 13, I spent at least an hour on each of my 15 offline installations. That was the straw that broke the camel's back.

My own clinic felt it too. As the owner, I need to know what's going on at the clinic when I'm out of the office. With the offline setup, that meant sacrificing one computer as a server that was always on, and reaching the clinic's data through AnyDesk.

## What changed with Laravel Cloud

My first deploy to Laravel Cloud was just smooth. It felt like magic. I push to `main` on GitHub, and Cloud builds and deploys. SSL, the CDN, DDoS protection, the MySQL database and the scheduler are settings on one screen, not servers I look after. Today I shipped five releases in four hours without opening an SSH session. For the clinics on the hosted version, an upgrade like Laravel 13 is now one deploy, not an hour per clinic.

My own clinic was the first to move online. I can check what's happening there from anywhere, without a dedicated server computer or AnyDesk. Today 15 clinics are on the hosted version, because they find it more reliable and more secure. Another 20 are waiting to move from their offline installs.

What hooked me was the pay-as-you-go billing. On Laravel Cloud's Starter plan, I paid zero dollars to begin with. I only pay for what the app actually uses, so I'm in control of my server costs, and I can pass that on. My own Starter plan for clinics is GH₵100 a month, about $9. A lot of the clinics that sign up had been priced out by other software vendors. Now they can afford proper clinic software too.

More clinics means more data and more traffic, and Cloud bills for the time your app is awake. This post is about how I got my app, database and queue worker to sleep while the clinics are closed, so I'm not paying for empty hours. I didn't add any new infrastructure. It came down to the scheduler, one config file and a handful of environment variables.

![The Laravel Cloud canvas for my app at 21:36: the App cluster asleep for 25 minutes and the MySQL database asleep for 10](/images/blog/cloud-canvas-app-and-database-asleep.jpg)

## One codebase, two homes

The app is Laravel and Livewire on MySQL. I didn't want to maintain two products, so the same code ships two ways: offline on a clinic's own PC, which still suits clinics with shaky internet, and hosted on Laravel Cloud for many clinics at once.

One flag decides which mode you're in. It lives in `config/tenancy.php`:

```php
'enabled' => env('TENANCY_CONTEXT_ENABLED', false),
```

When it's on, every model is scoped to the active clinic and branch. If the app can't work out which clinic you belong to, the scopes fail closed and you see nothing. With patient records, that's the only kind of failure I'm comfortable with.

The flag also made the switch-over less risky. I deployed the new migrations with it off, so clinics carried on as normal. Then I ran `php artisan tenancy:reconcile --json` to check that every user and record had landed in one clinic with a Main Branch. Patient counts, stock and money totals had to match before and after. Only once they did would I flip the flag, clear the config and restart the workers.

Almost everything else in this post hangs off that same flag.

## The scheduler was my biggest bill

The offline app does a lot on a timer: SMS reminders, recalls, billing runs, and a heartbeat every minute so I know the scheduler is alive. On a clinic's PC, that costs nothing. On Cloud, it's a different story.

At every deploy, Cloud runs `php artisan schedule:list`, saves the cron times, and wakes a sleeping environment whenever a task is due. The [scheduled tasks docs](https://laravel.com/cloud/docs/scheduled-tasks) explain how. Waking the app wakes the database too, and you pay for the time both are up. So an innocent every-minute heartbeat means the app never sleeps at all.

The obvious fix is Laravel's `->between('7:00', '18:00')`. It doesn't help. That filter runs inside the app, so Cloud still wakes it every minute just so the app can say "not now".

What works is putting the hours into the cron expression itself. I wrote a small `HostedSchedule` class that builds the cron strings:

```php
public static function daytime(string $minutes): string
{
    [$from, $to] = self::hours(); // e.g. 7-18

    return "{$minutes} {$from}-{$to} * * ".self::workingDays();
}
```

The clinic day and the quiet days come from two env variables, `SCHEDULE_DAY_HOURS=7-18` and `SCHEDULE_QUIET_DAYS=0`. Then each task gets one timing offline and another on Cloud:

- Tasks that run every minute offline run hourly on Cloud, and only from 07:00 to 18:59 on working days.
- On Sundays, when clinics hardly open, they run once at the end of the day to catch up.
- The night jobs, like billing, log pruning and storage snapshots, move to the first minutes of the clinic day. Nothing runs overnight.

Running hourly instead of every minute meant the tasks had to know how long they'd been asleep. Reminder commands call `HostedSchedule::hoursSincePreviousRun()`. On a normal weekday hour it returns 1. First thing in the morning, it returns the whole gap since the evening before, so no appointment reminder slips through.

The scheduler health check needed the same treatment. A heartbeat that's been silent since 7 p.m. isn't broken, it's asleep, so the check now allows silence back to the last scheduled run.

One more thing I added before I needed it. If Cloud ever runs more than one replica, each replica runs the scheduler, and patients would get every SMS twice. Laravel's [`onOneServer()`](https://laravel.com/docs/scheduling#running-tasks-on-one-server) prevents that, so one loop at the end of the kernel applies it to everything:

```php
if ($hosted) {
    foreach ($schedule->events() as $event) $event->onOneServer();
}
```

Each task grabs a lock in the shared cache first, so it runs once, not once per server.

Does it work? At 21:36 tonight, while I was writing this, the Cloud canvas showed my App cluster asleep for 25 minutes and the database for 10. The replica graph for the last day is flat at zero overnight, apart from a few short wakes, then sits at one through the clinic day.

![App cluster metrics for the last day: replicas at zero overnight and one through the clinic day](/images/blog/app-cluster-metrics-last-day.jpg)

## A queue worker that sleeps with the app

SMS and WhatsApp messages are a big deal for my clinics: appointment reminders, recalls, balance reminders, visit receipts. The gateways aren't always quick, and the WhatsApp client waits up to 15 seconds. A receptionist with a queue of patients shouldn't be watching a spinner while that happens, so on Cloud every message goes through the queue.

The queue runs on a Cloud [worker cluster](https://laravel.com/cloud/docs/workers), separate from the App cluster. It's one background process, `php artisan queue:work database`, on the default queue, using Flex 512 MiB and scaling between one and two replicas. I turned on "Scale to zero with app cluster", so the worker sleeps when the app sleeps and wakes up when traffic comes in.

![Worker cluster settings: Scale to zero with app cluster on, Scheduler off, and one queue:work background process](/images/blog/worker-cluster-queue-work.jpg)

That broke an assumption in my own code. Originally, the app only queued a message if a worker had checked in within the last 90 seconds; otherwise it sent the SMS right there in the request. That was deliberate: a queued SMS with no worker would sit there forever with the clinic's credit already taken. But right after the worker wakes up, there might not be a fresh heartbeat yet.

So the dispatcher has a flag for queues whose workers come and go:

```php
// config/queue.php
'managed' => (bool) env('QUEUE_MANAGED', false),
```

```php
return app(ClinicAccessService::class)->hosted()
    && config('queue.connections.'.config('queue.default').'.driver') !== 'sync'
    && (config('queue.managed') || $this->workerRunning());
```

With the flag on, messages go straight onto the queue without waiting for a heartbeat. Jobs are dispatched with `->afterCommit()`, so one never runs before its message log row exists. And as a safety net, `sms:send-stuck` runs in the hourly daytime slots and sends anything that's been waiting too long.

## Files and backups on a disk that forgets

Offline, the app backs up the database every five minutes and copies archives to USB drives twice a day. None of that makes sense on Cloud. The server disk there is temporary: it's wiped on every deploy and not shared between replicas, so an archive written to it is gone by the next release.

So when tenancy is on, the app doesn't schedule its own backups at all:

```php
if (! config('tenancy.enabled') && LicenseService::has(Feature::SCHEDULED_BACKUPS)) {
    $schedule->command('backup:run --only-db')->everyFiveMinutes();
    // ...
}
```

Recovery relies on Cloud's own database backups instead. I also hid the full backup and restore screen from hosted clinic admins, because a full backup would contain every other clinic's data too.

Files went into Cloud's [object storage buckets](https://laravel.com/cloud/docs/resources/object-storage). Patient documents like fundus photos, OCT scans and letters go into a private bucket, and staff download them through an authenticated route that checks which clinic they belong to. Logos and expense receipts sit on a public disk. Every clinic's files live under `clinics/{uuid}/`, which makes it easy to see who's using how much space. Offline, the same config simply falls back to the local disk.

## Knowing which clinic costs what

Cloud sends me one bill for the whole app, but I charge clinics by plan. To keep the plans fair, I wanted to know which clinics actually use the most. So I wrote a small middleware, `MeterClinicUsage`. It sits first in the web group, wrapping the tenant middleware, and for every clinic request it notes the page views and Livewire actions, the bytes in and out, server time, database time and query count, and which staff were active.

It writes all of that in `terminate()`, after the response has already gone to the browser, so nobody waits on it. And when I'm inside a clinic's account doing support as platform admin, that traffic isn't counted against them.

Once a day, at the start of the clinic day, `usage:snapshot-storage` counts each clinic's rows across every table with a `clinic_id`, and lists each clinic's folder in the buckets to add up file sizes. It all lands on a Platform → Usage screen, so when the bill comes I can see where it came from.

## Load testing 20 clinics, and what it costs

Before saying yes to more clinics, I wanted to know what would break first. I seeded a separate local database with a year of fake data for 20 clinics: 80,000 patients, 125,000 visits, 62,000 optical orders, 188,000 sales and 246,000 payments, about 437 MB in total. Then I opened the busiest screens in headless Chrome and logged server time, queries and page size.

The good news: with a warm cache, every screen loaded in under about half a second. Three things stood out, though.

The database was the bottleneck, not the app. A year of 20 busy clinics comes to about 440 MB, and my MySQL Flex 512 MiB database was already running at 95–100% memory. I've since moved it to Flex 1 GiB, and I expect to need 2 GiB around year two.

Cold starts are real. The first dashboard after sign-in took 2.6 seconds locally with an empty database cache. On Cloud, that's what the first person in the morning sees while the app wakes up.

The biggest one: my own polling was keeping the app awake. Every open tab pings `/pulse` every 20 seconds for notifications. With about six tabs open for ten hours, that's around 11,000 requests per clinic per day, far more than real page views. Scale to zero can't save anything while your own frontend sends a request every few seconds.

The fixes turned out to be small. Polling now drops to once a minute after five idle minutes, and speeds back up on the next click or keypress. I added five composite indexes, such as `(clinic_id, branch_id, created_at)` on payments. Totals for closed months are kept for up to 30 minutes instead of being recalculated every time, and the cash book shows one row per day for long periods.

| Screen | Before | After |
| --- | --- | --- |
| Optical reports | 513 ms | 325 ms |
| Optical profit and loss | 434 ms | 240 ms |
| Cash book | 351 ms (372 KB) | 258 ms (102 KB) |
| Lab workbench | 268 ms | 192 ms |

Here's my rough monthly estimate for 20 clinics on the Growth plan, using Cloud's published [pricing](https://laravel.com/cloud/pricing) in November 2026:

| Item | Per month |
| --- | --- |
| Growth base fee, less the $5 usage credit | $15 |
| App compute, awake about 14 hours a day | $7–24 |
| MySQL database | $14–24 |
| Database storage and bandwidth | $0–6 |
| **Total** | **about $37–69, or $2–3.50 per clinic** |

That doesn't include the worker cluster (up to $14 a month at its size, according to its settings panel), object storage, SMS or email. It's an estimate, not an invoice. A spending limit with alerts is how I'll check it against reality after the first month. But even if it lands at the top of that range, $2–3.50 a clinic is why I can charge GH₵100 (about $9) a month for Starter and still keep the lights on.

## If you want to try this on your own app

Here's the order I'd do it in on a fresh environment.

1. **Turn on the scheduler.** Click the App cluster on the canvas, enable the Scheduler toggle, then save and redeploy. Cloud will run `schedule:run` every minute while the app is awake.
2. **Add the environment variables** in the environment's settings:

    ```bash
    TENANCY_CONTEXT_ENABLED=true
    SCHEDULE_DAY_HOURS=7-18
    SCHEDULE_QUIET_DAYS=0
    QUEUE_CONNECTION=database
    QUEUE_MANAGED=true
    ```

3. **Check your schedule before you deploy.** Run `php artisan schedule:list` locally with the same values. Nothing should run more often than hourly, and nothing between 19:00 and 07:00. Cloud only reads this list at deploy time, so schedule changes need a redeploy.
4. **Keep the sleep timeout below your shortest wake interval.** A task every five minutes with a five-minute timeout means the app never sleeps. With hourly tasks, anything under an hour is fine.
5. **Add a worker cluster and a bucket.** Give the worker cluster a background process running `php artisan queue:work database`, and turn on "Scale to zero with app cluster". Leave its own Scheduler toggle off, so the scheduler only runs on the App cluster. Point your documents disk at the private bucket, then deploy.
6. **Give it a day.** Look at the compute and database graphs the next morning. You want to see both flat from evening until 07:00.

One detail from the Cloud docs is easy to miss: `onOneServer()` and `withoutOverlapping()` both take a cache lock on every run. With a task running every minute, those lookups alone can keep your cache or database awake. Moving my frequent tasks to hourly solved that as well.

## What I'd tell another Laravel developer

Read your schedule like a bill. Every cron time is a wake-up you pay for, so put the hours and days into the cron expression, not into `->between()`.

Go looking for background traffic. Polling, health checks and bots will keep an app awake long after the last real user has gone home. Measure them before you count on scale to zero.

Add `onOneServer()` before you ever scale out. A slow page is annoying. A patient getting the same reminder twice, or a clinic getting billed twice, is worse.

Treat the server disk as temporary. Files belong in buckets, and backups come from the managed database.

Meter per tenant from day one, so when the bill arrives you know who drove it.

And keep one codebase. For me, a single environment variable decides whether the app runs for one clinic offline or for 15 on Cloud.

For years I wouldn't put patient records on a server I had to look after myself. Laravel Cloud gave me autoscaling, queue workers that sleep with the app, and scale to zero, with almost no ops work. What made it affordable was one simple habit: knowing exactly when my app needs to be awake, and letting it sleep the rest of the time.
