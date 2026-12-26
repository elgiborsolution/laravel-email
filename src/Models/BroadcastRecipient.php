<?php

namespace ESolution\LaravelEmail\Models;

use ESolution\LaravelEmail\Database\Factories\BroadcastRecipientFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class BroadcastRecipient extends Model
{
    use HasFactory;

    protected $table = 'le_broadcast_recipients';
    protected $fillable = ['broadcast_id','email','name','token','status','error','sent_at','provider_message_id','opened_at','unsubscribed_at','bounced_at'];
    protected $casts = [
        'sent_at'=>'datetime','opened_at'=>'datetime','unsubscribed_at'=>'datetime','bounced_at'=>'datetime'
    ];

    /** Recipient id for an email token, including tokens of duplicate rows merged by the 2.1 migration. */
    public static function idForToken(?string $token): ?int
    {
        if (!is_string($token) || $token === '') {
            return null;
        }
        $id = static::where('token', $token)->value('id')
            ?? \Illuminate\Support\Facades\DB::table('le_broadcast_recipient_token_aliases')->where('token', $token)->value('recipient_id');

        return $id ? (int) $id : null;
    }

    protected static function newFactory(): BroadcastRecipientFactory
    {
        return BroadcastRecipientFactory::new();
    }
}
