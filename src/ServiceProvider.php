<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\{Event, Gate, View};
use Seat\Services\AbstractSeatPlugin;
use Seat\Web\Acl\Policies\GlobalPolicy;

class ServiceProvider extends AbstractSeatPlugin
{
    public function getName(): string { return 'connector-services'; }
    public function getDescription(): string { return __('connectors::ui.subtitle'); }
    public function getPackagistVendorName(): string { return 'clarynaa'; }
    public function getPackagistPackageName(): string { return 'connector-services'; }
    public function getPackageRepositoryUrl(): string { return 'https://github.com/Clarynaa/Connector-Services'; }

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/connector-services.php', 'connector-services');
        $this->mergeConfigFrom(__DIR__.'/../config/sidebar.php', 'package.sidebar');
        $this->registerPermissions(__DIR__.'/../config/permissions.php', 'communications');
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'connectors');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'connectors');
        $this->loadRoutesFrom(__DIR__.'/routes.php');
        Gate::define('communications.manage', GlobalPolicy::class.'@manage');
        if (config('package.sidebar.settings.entries') !== null) {
            config(['package.sidebar.settings.entries.connector-services' =>
                config('package.sidebar.connector-services.entries.1')]);
        }

        Event::listen(RouteMatched::class, static function (RouteMatched $event) {
            if ($event->route->named('seatcore::configuration.access.roles*')) {
                Access::registerServers();
            }
        });
        View::composer('web::includes.notifications', static fn () => Notices::display());
        View::composer('web::configuration.access.partials.permissions', static function () {
            Access::translateServers();
        });

        if ($this->app->runningInConsole()) {
            $this->commands([SyncCommand::class, MumbleCheckCommand::class]);
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule) {
                $schedule->command('connector-services:sync')->everyFiveMinutes()->withoutOverlapping(60)->runInBackground();
            });
        }
    }
}
