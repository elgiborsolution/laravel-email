<?php

namespace ESolution\LaravelEmail\Tests\Feature;

use ESolution\LaravelEmail\Tests\TestCase;
use Illuminate\Support\Facades\Log;

class LegacyConfigBothFilesWarningTest extends TestCase
{
    private static ?string $dir = null;

    protected function defineEnvironment($app)
    {
        parent::defineEnvironment($app);
        self::$dir = sys_get_temp_dir().'/le-cfg-'.uniqid();
        mkdir(self::$dir);
        $app->useConfigPath(self::$dir);
        Log::spy();

        if ($this->name() === 'test_warns_once_when_both_files_are_published') {
            touch(self::$dir.'/esolution_email.php');
            $app['config']->set('laravel_email', ['max_recipients_per_request' => 5]);
        } elseif ($this->name() === 'test_no_warning_with_only_old_file') {
            $app['config']->set('laravel_email', ['max_recipients_per_request' => 5]);
        } else { // only new file
            touch(self::$dir.'/esolution_email.php');
        }
    }

    protected function tearDown(): void
    {
        @unlink(self::$dir.'/esolution_email.php');
        @rmdir(self::$dir);
        parent::tearDown();
    }

    public function test_warns_once_when_both_files_are_published(): void
    {
        Log::shouldHaveReceived('warning')->once()->withArgs(fn ($m) => str_contains($m, 'laravel_email.php win'));
        $this->assertSame(5, config('esolution_email.max_recipients_per_request'));
    }

    public function test_no_warning_with_only_old_file(): void
    {
        Log::shouldNotHaveReceived('warning');
    }

    public function test_no_warning_with_only_new_file(): void
    {
        Log::shouldNotHaveReceived('warning');
    }
}
