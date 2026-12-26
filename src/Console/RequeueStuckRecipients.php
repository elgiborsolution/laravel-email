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
        // Rows left in "sending" (worker died mid-send) are not touched: they may already be delivered.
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

        return self::SUCCESS;
    }
}
