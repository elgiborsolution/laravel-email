<?php

namespace ESolution\LaravelEmail\Models;

use ESolution\LaravelEmail\Database\Factories\BroadcastFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Broadcast extends Model
{
    use HasFactory;

    protected $table = 'le_broadcasts';
    protected $fillable = ['name','template_id','provider_key','status','headers','custom_args'];
    protected $casts = ['headers'=>'array','custom_args'=>'array'];

    protected static function newFactory(): BroadcastFactory
    {
        return BroadcastFactory::new();
    }
}
