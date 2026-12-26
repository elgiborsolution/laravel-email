<?php

namespace ESolution\LaravelEmail\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use ESolution\LaravelEmail\Models\{Broadcast, BroadcastRecipient, EmailTemplate, Suppression};
use ESolution\LaravelEmail\Support\MailManager;
use Carbon\Carbon;

class SendEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Retries are safe against duplicate jobs: each attempt must atomically claim the recipient (queued -> sending).
    public int $tries = 3;
    public array $backoff = [60, 300];

    public int $broadcastId;
    public int $recipientId;

    public function __construct(int $broadcastId, int $recipientId)
    {
        $this->broadcastId = $broadcastId;
        $this->recipientId = $recipientId;
    }

    public function handle(MailManager $manager): void
    {
        // Atomic claim: a duplicate job or overlapping worker affects 0 rows and stops here.
        $claimed = BroadcastRecipient::whereKey($this->recipientId)->where('status', 'queued')
            ->whereNull('sent_at')->update(['status' => 'sending']);
        if ($claimed !== 1) {
            return;
        }

        try {
            $this->send($manager);
        } catch (\Throwable $e) {
            // Release for the next attempt; failed() marks it failed once retries run out.
            BroadcastRecipient::whereKey($this->recipientId)->where('status', 'sending')->update(['status' => 'queued']);
            throw $e;
        }
    }

    public function failed(?\Throwable $e): void
    {
        BroadcastRecipient::whereKey($this->recipientId)->whereIn('status', ['queued', 'sending'])->update([
            'status' => 'failed',
            // Driver messages carry no credentials; class name only if there is no message.
            'error' => Str::limit($e?->getMessage() ?: ($e ? get_class($e) : 'Job failed'), 490),
        ]);
    }

    private function send(MailManager $manager): void
    {
        $broadcast = Broadcast::findOrFail($this->broadcastId);
        $rcpt = BroadcastRecipient::findOrFail($this->recipientId);

        // Suppression check (global)
        if (Suppression::where('email', strtolower($rcpt->email))->exists()) {
            $rcpt->update(['status' => 'skipped']);
            return;
        }

        $tpl = EmailTemplate::findOrFail($broadcast->template_id);

        $trackUrl = route('laravel_email.track', ['token' => $rcpt->token]);
        $unsubscribeUrl = route('laravel_email.unsubscribe', ['token' => $rcpt->token]);

        $html = str_replace(
            ['{{name}}','{{email}}','{{unsubscribe_url}}','{{tracking_pixel}}'],
            [
                e($rcpt->name ?? ''),
                e($rcpt->email),
                e($unsubscribeUrl),
                '<img src="'.e($trackUrl).'" alt="" width="1" height="1" style="display:none">'
            ],
            $tpl->html ?? ''
        );

        $text = str_replace(
            ['{{name}}','{{email}}','{{unsubscribe_url}}'],
            [$rcpt->name ?? '', $rcpt->email, $unsubscribeUrl],
            $tpl->text ?? ''
        );

        $headers = $broadcast->headers ?? [];
        if (config('esolution_email.list_unsubscribe')) {
            $headers['List-Unsubscribe'] = '<'.$unsubscribeUrl.'>';
            $headers['List-Unsubscribe-Post'] = 'List-Unsubscribe=One-Click';
        }

        $message = [
            'from' => [
                'email' => $tpl->from_email ?: config('mail.from.address'),
                'name'  => $tpl->from_name ?: config('mail.from.name'),
            ],
            'to' => [['email' => $rcpt->email, 'name' => $rcpt->name]],
            'subject' => $tpl->subject,
            'html' => $html,
            'text' => $text,
            'headers' => $headers,
            'custom_args' => array_merge($broadcast->custom_args ?? [], [
                'broadcast_id' => $broadcast->id,
                'recipient_id' => $rcpt->id,
                'recipient_token' => $rcpt->token,
            ]),
        ];

        $driver = $manager->driver($broadcast->provider_key);
        $resp = $driver->send($message);

        $rcpt->status = 'sent';
        $rcpt->error = null;
        $rcpt->sent_at = Carbon::now();
        $rcpt->provider_message_id = $resp['provider_message_id'] ?? null;
        $rcpt->save();
    }
}
