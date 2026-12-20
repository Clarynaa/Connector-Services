<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Support\Facades\{Cache, Log};
use Seat\Web\Models\User;
use Throwable;

class Synchronizer
{
    public function run(Link $link, bool $reset = false, bool $testName = false, bool $prepared = false): bool
    {
        if ($reset) {
            $link->update(['removing' => true]);
        }

        $lock = Cache::lock('connectors:link:'.$link->id, 900);
        if (!$lock->get()) {
            return false;
        }

        try {
            $link = Link::find($link->id);
            if (!$link) {
                return !$testName;
            }
            $server = $link->server;
            $user = User::find($link->user_id);
            $remove = $link->removing || !$user || !$server->joinable($user);
            if ($testName && $remove) {
                return false;
            }
            $adapter = $server->adapter();
            $pending = false;
            $roles = [];
            if (!$remove) {
                $squads = $server->memberSquads($user);
                if (!$prepared && $server->hasAutoRoles()) {
                    $pending = !app(RoleProvisioner::class)->sync($server, $squads);
                }
                $roles = $server->rolesFor($user, $squads, $pending);
            }
            // Journal intended grants first so even partial remote writes can be undone.
            $link->update([
                'managed' => array_values(array_unique([...$link->managed, ...$roles])),
                'removing' => $remove,
            ]);
            // No membership call is needed to unlink an identity with no
            // managed roles. Mumble also owns a registration to remove.
            if (!$remove || $link->managed || $server->driver === 'mumble') {
                $current = $adapter->synchronize($server, $link, $roles);
            }
            if ($remove) {
                $link->delete();
                return true;
            }

            // A name failure must not undo or hide successfully reconciled roles.
            $link->update(['managed' => $roles, 'synced_at' => now(), 'failed' => $pending, 'name_error' => null]);
            if (!$server->sync_names && !$testName) {
                return !$pending;
            }
            try {
                $desired = $server->pilotName($user);
                if ($desired === null) {
                    $error = 'name_missing';
                } elseif ($desired !== $current) {
                    $adapter->rename($server, $link, $desired);
                }
            } catch (Throwable $e) {
                $error = $server->driver === 'discord' && $e->getCode() === 403
                    ? 'name_forbidden' : 'name_failed';
            }
            if (isset($error)) {
                Log::warning('Connector name sync failed', ['link' => $link->id, 'reason' => $error]);
                $link->update(['failed' => true, 'name_error' => $error]);
                return false;
            }
            return !$pending;
        } catch (Throwable $e) {
            // HTTP exceptions may contain credentials, OAuth codes or request bodies.
            Log::warning('Connector sync failed', ['link' => $link?->id, 'type' => get_class($e)]);
            $link?->update(['failed' => true, 'name_error' => null]);
            return false;
        } finally {
            $lock->release();
        }
    }
}
