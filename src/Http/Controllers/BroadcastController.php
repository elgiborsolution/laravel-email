<?php

namespace ESolution\LaravelEmail\Http\Controllers;

use Illuminate\Http\Request;
use ElgiborSolution\Support\Http\ApiResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use ESolution\LaravelEmail\Models\{Broadcast, BroadcastRecipient};
use ESolution\LaravelEmail\Jobs\SendEmailJob;

class BroadcastController extends Controller
{
    /** Create a draft broadcast from a template. */
    public function create(Request $r)
    {
        $data = $r->validate([
            'name' => 'required|string',
            'template_id' => 'required|integer|exists:le_email_templates,id',
            'provider_key' => 'nullable|string',
            'headers' => 'nullable|array',
            'headers.*' => ['string', 'not_regex:/[\r\n]/'],
            'custom_args' => 'nullable|array',
        ]);
        foreach (array_keys($data['headers'] ?? []) as $name) {
            if (!$this->isAllowedHeaderName((string) $name)) {
                throw ValidationException::withMessages(['headers' => "Header [$name] is not allowed."]);
            }
        }
        $data['status'] = 'draft';
        $broadcast = Broadcast::create($data);

        return ApiResponse::enabled() ? ApiResponse::created($broadcast) : $broadcast;
    }

    /** Add recipients to a broadcast; addresses already on it are ignored. Returns the number added. */
    public function addRecipients(Request $r, Broadcast $broadcast)
    {
        $payload = $r->validate([
            'recipients' => 'required|array|max:'.(int) config('esolution_email.max_recipients_per_request', 1000),
            // email/name form the To header: no CR/LF.
            'recipients.*.email' => ['required', 'email', 'not_regex:/[\r\n]/'],
            'recipients.*.name' => ['nullable', 'string', 'not_regex:/[\r\n]/'],
        ]);

        $rows = [];
        foreach ($payload['recipients'] as $item) {
            $rows[] = [
                'broadcast_id' => $broadcast->id,
                'email' => strtolower($item['email']),
                'name' => $item['name'] ?? null,
                'token' => (string) Str::uuid(),
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        // Unique (broadcast_id, email): an address already on the broadcast is ignored, never added twice.
        $added = DB::table('le_broadcast_recipients')->insertOrIgnore($rows);
        return ApiResponse::enabled() ? ApiResponse::success(['added' => $added]) : response()->json(['added' => $added]);
    }

    /** Queue a draft broadcast for sending (rate-limited per `rate_limit_per_minute`); 409 if already started. */
    public function start(Request $r, Broadcast $broadcast)
    {
        $rpm = (int) config('esolution_email.rate_limit_per_minute', 600);
        $delaySeconds = 60 / max(1, $rpm);

        // Atomic draft -> queued transition: a repeated or concurrent start must not queue everyone twice.
        $claimed = Broadcast::whereKey($broadcast->id)->where('status', 'draft')->update(['status' => 'queued']);
        if (!$claimed) {
            return ApiResponse::enabled()
                ? ApiResponse::error('Broadcast already started.', 409)
                : response()->json(['message' => 'Broadcast already started.'], 409);
        }

        $i = 0;
        foreach (BroadcastRecipient::where('broadcast_id', $broadcast->id)->where('status', 'queued')->cursor() as $rcpt) {
            SendEmailJob::dispatch($broadcast->id, $rcpt->id)->delay(now()->addSeconds((int)($i*$delaySeconds)));
            $i++;
        }
        $broadcast->update(['status' => 'sending']);
        return ApiResponse::enabled() ? ApiResponse::success(['queued' => $i]) : response()->json(['queued' => $i]);
    }

    /** Custom headers must not override addressing, content or headers the package sets itself. */
    protected function isAllowedHeaderName(string $name): bool
    {
        if (!preg_match('/^[A-Za-z0-9-]+$/', $name)) {
            return false;
        }
        $reserved = '/^(from|to|cc|bcc|reply-to|subject|content-.*|mime-version|return-path|sender'
            .(config('esolution_email.list_unsubscribe') ? '|list-unsubscribe|list-unsubscribe-post' : '').')$/i';

        return !preg_match($reserved, $name);
    }
}
