<?php

namespace ESolution\LaravelEmail\Database\Factories;

use ESolution\LaravelEmail\Models\Broadcast;
use ESolution\LaravelEmail\Models\EmailTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Broadcast> */
class BroadcastFactory extends Factory
{
    protected $model = Broadcast::class;

    public function definition(): array
    {
        return [
            'name' => 'Broadcast '.Str::random(6),
            'template_id' => EmailTemplate::factory(),
            'provider_key' => null,
            'status' => 'draft',
        ];
    }
}
