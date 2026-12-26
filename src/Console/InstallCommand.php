<?php

namespace ESolution\LaravelEmail\Console;

use ElgiborSolution\Support\Console\InstallsPackage;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    use InstallsPackage;

    protected $signature = 'laravel-email:install {--force : Overwrite already published files}';

    protected $description = 'Publish the laravel-email config and print the next setup steps';

    public function handle(): int
    {
        $this->publishTags(['laravel-email-config']);
        $this->permissionsHint('esolution_email');
        $this->nextSteps([
            'php artisan migrate (migrations are loaded from the package)',
            'Run a queue worker (broadcast sends are queued jobs)',
            'Set SENDGRID_API_KEY and SENDGRID_WEBHOOK_PUBLIC_KEY in .env',
        ]);

        return self::SUCCESS;
    }
}
