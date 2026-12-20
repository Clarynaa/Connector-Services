<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Support\Facades\Schema;
use Seat\Web\Models\User;

final class Notices
{
    public static function forUser(User $user): array
    {
        $messages = [];
        $servers = Server::whereNotNull('policy')
            ->with(['links' => fn ($query) => $query->where('user_id', $user->id)])->get();
        foreach ($servers as $server) {
            if (empty($server->policy['notify']) || $server->mode() === 'preview') {
                continue;
            }
            $link = $server->links->first();
            if (!$link) {
                if ($server->mode() === 'grant' && $server->joinable($user)) {
                    $messages[] = __('connectors::migration.invite', ['server' => $server->name])
                        . (empty($server->policy['until']) ? '' : ' · '.gmdate('Y-m-d H:i', $server->policy['until']).' UTC');
                }
                continue;
            }
            $plan = new AccessPlan($link->setRelation('server', $server));
            $dates = array_filter($plan->due);
            if ($dates) {
                $messages[] = __('connectors::migration.warning', [
                    'server' => $server->name, 'date' => gmdate('Y-m-d H:i', min($dates)).' UTC',
                ]);
            }
        }
        return $messages;
    }

    public static function display(): void
    {
        if (!auth()->check() || session()->has('notice')) {
            return;
        }
        // The layout can also render on the first request before migrations.
        try {
            $messages = self::forUser(auth()->user());
            if ($messages) {
                session()->now('notice', $messages);
            }
        } catch (\Illuminate\Database\QueryException $e) {
            if (Schema::hasColumn('connector_servers', 'policy')) {
                throw $e;
            }
        }
    }
}
