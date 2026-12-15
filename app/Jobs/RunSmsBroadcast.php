<?php

namespace App\Jobs;

use App\Models\SmsBroadcast;
use App\Services\Messaging\SmsBroadcastRunner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * One batch of a Communications → Broadcast, then the next batch is queued. Each message is its own
 * SendSmsMessage job, so this only checks, charges and logs. Tenant context travels in the payload.
 * Not retried: a lost batch is picked up again by sms:send-stuck or the open Broadcast page.
 */
class RunSmsBroadcast implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;
    public int $timeout = 280;

    public function __construct(public int $broadcastId)
    {
    }

    public function handle(SmsBroadcastRunner $runner): void
    {
        $broadcast = SmsBroadcast::find($this->broadcastId);
        if (! $broadcast || $broadcast->status !== 'running') return;

        // Another batch of this send is already running: it queues the next one itself.
        if ($runner->runBatch($broadcast, SmsBroadcastRunner::QUEUE_BATCH)) {
            $runner->carryOn($broadcast);
        }
    }
}
