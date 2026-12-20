<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Support\Facades\{Cache, DB, Log};
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class RoleProvisioner
{
    /** Resolve only explicitly opted-in bindings. Never export unbound squads. */
    public static function targets(Server $server, ?array $limit = null): array
    {
        if (!$server->enabled || !$server->adapter()::AUTO_ROLES) {
            return [];
        }
        $ids = collect($server->bindings)->where('auto', true)->pluck('squad')->filter()->all();
        if ($limit !== null) {
            $ids = array_intersect($ids, $limit);
        }
        if (!$ids) {
            return [];
        }
        $targets = DB::table('squads')->whereIn('id', $ids)->pluck('name', 'id');
        $known = $server->squadRoles()->whereIn('squad_id', $ids)->pluck('role', 'squad_id');
        return $targets->map(function ($name, $id) use ($server, $known) {
            // Mumble channel ACLs refer to group names. Keep the initial key stable.
            if ($server->driver === 'mumble') {
                return $known[$id] ?? rtrim(substr("seat_{$id}_".Str::slug($name, '_'), 0, 64), '_');
            }
            return trim(mb_substr(trim($name), 0, 80));
        })->all();
    }

    public function sync(Server $server, ?array $limit = null): bool
    {
        if ($server->mode() === 'preview' || !$server->hasAutoRoles() || !$server->enabled || $limit === []) {
            return true;
        }
        try {
            return Cache::lock('connectors:roles:'.$server->id, 900)->block(3, function () use ($server, $limit) {
                $server = $server->fresh();
                if (!$server || $server->mode() === 'preview' || !($targets = self::targets($server, $limit))) {
                    return true;
                }
                $driver = $server->adapter();
                try {
                    $inventory = $driver->roleInventory($server);
                } catch (Throwable $e) {
                    foreach (array_keys($targets) as $id) {
                        $server->squadRoles()->updateOrCreate(['squad_id' => $id], ['failed' => true]);
                    }
                    throw $e;
                }
                $ok = true;
                foreach ($targets as $id => $name) {
                    $mapping = $server->squadRoles()->firstOrNew(['squad_id' => $id]);
                    try {
                        $current = $inventory[$mapping->role] ?? null;
                        if ($name === '' || ($current['managed'] ?? false)) {
                            throw new RuntimeException('Invalid or protected role');
                        }
                        if (($current['name'] ?? null) !== $name && (!$current || $server->mode() === 'normal')) {
                            // An existing name alone never proves ownership.
                            foreach ($inventory as $remoteId => $item) {
                                if ((string) $remoteId !== $mapping->role && mb_strtolower($item['name']) === mb_strtolower($name)) {
                                    throw new RuntimeException('Name conflict');
                                }
                            }
                            $role = $driver->provision($server, $name, $current ? $mapping->role : null);
                            if (!preg_match($driver->rolePattern(), $role)) {
                                throw new RuntimeException('Invalid role reference');
                            }
                            $inventory[$role] = ['name' => $name];
                            $mapping->role = $role;
                        }
                        $mapping->failed = false;
                        $mapping->save();
                    } catch (Throwable $e) {
                        $ok = false;
                        $server->squadRoles()->updateOrCreate(['squad_id' => $id], ['failed' => true]);
                        Log::warning('Connector role provisioning failed', [
                            'server' => $server->id, 'squad' => $id, 'type' => get_class($e),
                        ]);
                    }
                }
                return $ok;
            });
        } catch (Throwable $e) {
            Log::warning('Connector role inventory failed', ['server' => $server->id, 'type' => get_class($e)]);
            return false;
        }
    }
}
