<?php

namespace ESolution\LaravelEmail\Database\Factories;

use ESolution\LaravelEmail\Models\EmailTemplate;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<EmailTemplate> No faker needed (apps may not install it). */
class EmailTemplateFactory extends Factory
{
    protected $model = EmailTemplate::class;

    public function definition(): array
    {
        return [
            'name' => 'template-'.Str::lower(Str::random(10)),
            'subject' => 'Hello {{name}}',
            'html' => '<p>Hi {{name}}</p><p><a href="{{unsubscribe_url}}">Unsubscribe</a></p>{{tracking_pixel}}',
            'text' => "Hi {{name}}\nUnsubscribe: {{unsubscribe_url}}",
            'from_email' => 'news@example.com',
            'from_name' => 'Example',
        ];
    }
}
