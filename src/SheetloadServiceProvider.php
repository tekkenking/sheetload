<?php

namespace Tekkenking\Sheetload;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class SheetloadServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sheetload.php', 'sheetload');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if (! $this->app->runningInConsole()) {
            return;
        }

        $this->publishes([__DIR__.'/../config/sheetload.php' => config_path('sheetload.php')], 'sheetload-config');
        $this->commands([RunCommand::class, ExportCommand::class, CleanCommand::class]);

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
            if (config('sheetload.schedule')) {
                // in the background, so the application's other tasks do not wait for a large file
                $schedule->command('sheetload:run')->everyMinute()->runInBackground();
                $schedule->command('sheetload:export')->everyMinute()->runInBackground();
                $schedule->command('sheetload:clean')->daily();
            }
        });
    }
}
