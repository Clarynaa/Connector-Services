<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Support\Facades\{Cache, Log};
use SeatPlugins\ConnectorServices\Drivers\Discord;
use Throwable;

class Synchronizer
{
    public function run(Link $link, bool $reset = false, bool $testName = false, bool $prepared = false): bool
    {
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
            if ($server->mode() === 'preview' || ($reset && $server->mode() !== 'normal')) {
                return false;
            }
            $plan = new AccessPlan($link, $reset);
            if ($testName && ($plan->unlink || $server->mode() !== 'normal')) {
                return false;
            }
            $adapter = $server->adapter();
            $pending = false;
            if (!$plan->unlink && !$prepared && $server->hasAutoRoles()) {
                $pending = !app(RoleProvisioner::class)->sync($server, $server->memberSquads($plan->user));
                $plan = new AccessPlan($link);
            }
            $user = $plan->user;
            $pending = $pending || $plan->pending;
            $remove = $plan->remove;
            // Disabling the server and voluntary Reset use ordinary managed-role
            // cleanup. Any subsequent unlinked scan starts its own grace period.
            $departure = $remove && !$reset && !$link->removing && $server->enabled
                && $adapter instanceof Discord && $server->allDiscordRoles();
            if ($plan->unlink && !$remove) {
                // Never rejoin, rename or regrant to an ineligible account during grace.
                $link->update(['losses' => $plan->losses ?: null]);
                return true;
            }
            $roles = $plan->wanted;
            $link->held = $plan->held;
            // Journal intended grants first so even partial remote writes can be undone.
            $link->update([
                'managed' => array_values(array_unique([...$link->managed, ...$roles])),
                'removing' => $remove && !$departure, 'losses' => $plan->losses ?: null,
            ]);
            if ($departure) {
                // Retain the loss timer on failure and recheck eligibility on retry.
                // This also covers accounts with no grants in the local journal.
                $adapter->revokeDeparted($server, $link);
            } elseif (!$remove || $link->managed || $server->driver === 'mumble') {
                $current = $adapter->synchronize($server, $link, $roles);
            }
            if ($remove) {
                $link->delete();
                return true;
            }

            // A name failure must not undo or hide successfully reconciled roles.
            $heldKeys = array_map(fn ($role) => 'role:'.$role, $plan->held);
            $link->update([
                'managed' => array_merge($roles, $plan->held),
                'losses' => array_intersect_key($plan->losses, array_flip($heldKeys)) ?: null,
                'synced_at' => now(), 'failed' => $pending, 'name_error' => null,
            ]);
            if ($server->mode() === 'grant' || (!$server->sync_names && !$testName)) {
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
