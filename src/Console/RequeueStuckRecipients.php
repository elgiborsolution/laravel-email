<?php

namespace ESolution\LaravelEmail\Console;

use ESolution\LaravelEmail\Jobs\SendEmailJob;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use Illuminate\Console\Command;

class RequeueStuckRecipients extends Command
{
    protected $signature = 'laravel-email:requeue-stuck {--minutes=60 : Only recipients queued longer than this}';
    protected $description = 'Re-dispatch send jobs for recipients of running broadcasts stuck in "queued" (e.g. lost jobs).';

    public function handle(): int
    {
        $cutoff = now()->subMinutes(max(1, (int) $this->option('minutes')));
        $n = 0;

        // Safe even if the original job is still pending: the job's atomic claim sends at most once.
        BroadcastRecipient::query()
            ->where('status', 'queued')
            ->where('updated_at', '<', $cutoff)
            ->whereIn('broadcast_id', fn ($q) => $q->select('id')->from('le_broadcasts')->whereIn('status', ['queued', 'sending']))
            ->each(function (BroadcastRecipient $r) use (&$n) {
                $r->touch();
                SendEmailJob::dispatch($r->broadcast_id, $r->id);
                $n++;
            });

        $this->info("Requeued $n recipient(s).");

        // Report only, never re-send: a worker may have died after the provider accepted the message.
        $sending = BroadcastRecipient::where('status', 'sending')->where('updated_at', '<', $cutoff)->orderBy('id');
        if ($count = $sending->count()) {
            $this->warn("$count recipient(s) stuck in \"sending\" (possibly delivered, not requeued). Check and set status manually:");
            $this->table(['id', 'broadcast_id', 'updated_at'], $sending->limit(50)->get(['id', 'broadcast_id', 'updated_at'])->toArray());
        }

        return self::SUCCESS;
    }
}
