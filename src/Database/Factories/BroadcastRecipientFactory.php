<?php

namespace ESolution\LaravelEmail\Database\Factories;

use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\BroadcastRecipient;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<BroadcastRecipient> Defaults to a queued (not yet sent) recipient, as the add-recipients API creates. */
class BroadcastRecipientFactory extends Factory
{
    protected $model = BroadcastRecipient::class;

    public function definition(): array
    {
        return [
            'broadcast_id' => Broadcast::factory(),
            'email' => Str::lower(Str::random(10)).'@example.com',
            'name' => 'Recipient',
            'token' => (string) Str::uuid(),
            'status' => 'queued',
        ];
    }
}
