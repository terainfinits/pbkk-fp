<?php

namespace App\Providers;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $hasTemp = (getenv('TEMP') !== false && getenv('TEMP') !== '')
                || (getenv('TMP') !== false && getenv('TMP') !== '');

            if (! $hasTemp) {
                $fallbackTmp = storage_path('framework/tmp');
                if (! is_dir($fallbackTmp)) {
                    @mkdir($fallbackTmp, 0777, true);
                }
                if (is_dir($fallbackTmp) && is_writable($fallbackTmp)) {
                    putenv('TEMP='.$fallbackTmp);
                    putenv('TMP='.$fallbackTmp);
                    $_ENV['TEMP'] = $fallbackTmp;
                    $_ENV['TMP'] = $fallbackTmp;
                    $_SERVER['TEMP'] = $fallbackTmp;
                    $_SERVER['TMP'] = $fallbackTmp;
                }
            }
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            \Illuminate\Foundation\Console\ServeCommand::$passthroughVariables = array_values(array_unique([
                ...\Illuminate\Foundation\Console\ServeCommand::$passthroughVariables,
                'TEMP',
                'TMP',
                'TMPDIR',
                'USERPROFILE',
                'LOCALAPPDATA',
                'COMSPEC',
                'PATHEXT',
                'HOMEDRIVE',
                'HOMEPATH',
            ]));
        }

        $this->configureDefaults();
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
