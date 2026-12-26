<?php

namespace ESolution\LaravelEmail\Http\Controllers;

use Illuminate\Http\Request;
use Dedoc\Scramble\Attributes\HeaderParameter;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use ESolution\LaravelEmail\Models\{BroadcastRecipient, Suppression};

class WebhookController extends Controller
{
    /**
     * SendGrid Event Webhook receiver.
     *
     * Body: JSON array of SendGrid event objects. Verified with the Signed Event Webhook (ECDSA) over
     * timestamp + raw body, when `webhook.verify` is on. Duplicate `sg_event_id`s are ignored; bounce, dropped,
     * spamreport and unsubscribe events add the address to the suppression list.
     */
    #[HeaderParameter('X-Twilio-Email-Event-Webhook-Timestamp', 'Unix timestamp signed together with the body; must be within `webhook.tolerance` seconds.', required: true, type: 'string')]
    public function sendgrid(Request $r)
    {
        if (!$this->hasValidSendgridSignature($r)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $events = $r->json()->all();
        if (!is_array($events)) return response()->json(['ok'=>true]);

        foreach ($events as $e) {
            $event = $e['event'] ?? null;
            $recipientId = (int)($e['recipient_id'] ?? 0);
            $token = $e['recipient_token'] ?? null;
            $email = $e['email'] ?? null;

            // Token wins over recipient_id: a merged duplicate's id no longer exists, its token is aliased.
            if (is_string($token) && ($tokenId = BroadcastRecipient::idForToken($token))) {
                $recipientId = $tokenId;
                $email = $email ?: DB::table('le_broadcast_recipients')->where('id', $tokenId)->value('email');
            }

            // Ids from the provider may point at rows deleted since the send: keep the event, drop the dangling FK
            // (both columns are nullable) so PostgreSQL doesn't 500 and SendGrid doesn't retry forever.
            if ($recipientId && !DB::table('le_broadcast_recipients')->where('id', $recipientId)->exists()) {
                $recipientId = 0;
            }
            $broadcastId = (int)($e['broadcast_id'] ?? 0);
            if ($broadcastId && !DB::table('le_broadcasts')->where('id', $broadcastId)->exists()) {
                $broadcastId = 0;
            }

            $sgEventId = isset($e['sg_event_id']) && is_scalar($e['sg_event_id']) ? (string) $e['sg_event_id'] : null;

            // SendGrid retries deliveries: a known sg_event_id is a no-op (unique index makes this race-safe).
            $inserted = DB::table('le_email_events')->insertOrIgnore([
                'broadcast_id' => $broadcastId ?: null,
                'recipient_id' => $recipientId ?: null,
                'sg_event_id' => $sgEventId,
                'event' => $event ?: 'unknown',
                'provider' => 'sendgrid',
                'payload' => json_encode($e),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            if (!$inserted) {
                continue;
            }

            if (in_array($event, ['bounce','dropped','spamreport','unsubscribe']) && $email) {
                Suppression::updateOrCreate(
                    ['email' => strtolower($email)],
                    ['reason' => $event === 'spamreport' ? 'spam' : ($event === 'dropped' ? 'bounce' : $event)]
                );
                // also mark on recipient row
                if ($recipientId) {
                    $q = DB::table('le_broadcast_recipients')->where('id',$recipientId);
                    if ($event === 'unsubscribe' || $event === 'spamreport') $q->update(['unsubscribed_at' => now()]);
                    if ($event === 'bounce' || $event === 'dropped') $q->update(['bounced_at' => now()]);
                }
            }
        }

        return response()->json(['ok'=>true]);
    }

    /**
     * SendGrid Signed Event Webhook: ECDSA (P-256, SHA-256) over timestamp . raw body.
     */
    protected function hasValidSendgridSignature(Request $r): bool
    {
        $cfg = config('esolution_email.webhook');
        if (!filter_var($cfg['verify'] ?? true, FILTER_VALIDATE_BOOLEAN)) {
            return true;
        }

        $key = trim((string) ($cfg['sendgrid_public_key'] ?? ''));
        $sig = base64_decode((string) $r->header('X-Twilio-Email-Event-Webhook-Signature'), true);
        $ts = (string) $r->header('X-Twilio-Email-Event-Webhook-Timestamp');

        if ($key === '' || !$sig || !ctype_digit($ts) || abs(time() - (int) $ts) > (int) ($cfg['tolerance'] ?? 300)) {
            return false;
        }

        if (!str_contains($key, 'BEGIN PUBLIC KEY')) {
            $key = "-----BEGIN PUBLIC KEY-----\n".chunk_split($key, 64, "\n")."-----END PUBLIC KEY-----\n";
        }

        return @openssl_verify($ts.$r->getContent(), $sig, $key, OPENSSL_ALGO_SHA256) === 1;
    }
}
