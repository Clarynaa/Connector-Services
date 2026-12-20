<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Support\Facades\Gate;
use Seat\Web\Acl\Policies\GlobalPolicy;
use Seat\Web\Models\User;

class Access
{
    public static function allows(User $user, string $key): bool
    {
        $ability = "communications.$key";
        if (!Gate::has($ability)) {
            Gate::define($ability, GlobalPolicy::class.'@'.$key);
        }

        return Gate::forUser($user)->allows($ability);
    }

    // SeAT reads this config both to render and to persist the role checkboxes.
    // Build it at request time so config:cache cannot freeze a list of servers.
    public static function registerServers(): void
    {
        $permissions = require __DIR__.'/../config/permissions.php';
        foreach (Server::orderBy('name')->get(['id', 'name']) as $server) {
            foreach (['view', 'join'] as $action) {
                $key = $action.'_'.$server->id;
                $permissions[$key] = [
                    'label' => "connectors::servers.$key",
                    'description' => "connectors::ui.{$action}_permission",
                ];
                Gate::define("communications.$key", GlobalPolicy::class.'@'.$key);
            }
        }
        config(['seat.permissions.communications' => $permissions]);
    }

    public static function translateServers(): void
    {
        $lines = [];
        foreach (Server::all(['id', 'name']) as $server) {
            foreach (['view', 'join'] as $action) {
                $lines["servers.{$action}_{$server->id}"] = __('connectors::ui.'.$action).' · '.$server->name;
            }
        }
        app('translator')->addLines($lines, app()->getLocale(), 'connectors');
    }
}
