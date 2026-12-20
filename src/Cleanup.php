<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\{Collection, Model};
use Illuminate\Support\Facades\{Cache, DB};
use Throwable;

/** One manually approved or automatically detected unlinked role membership. */
class Cleanup extends Model
{
    protected $table = 'connector_cleanups';
    protected $guarded = ['id'];
    public $timestamps = false;
    protected $casts = ['automatic' => 'boolean'];

    public static function unlinked(Server $server): array
    {
        $members = $server->adapter()->roster($server, $server->boundRoles());
        $links = $server->links()->get(['remote_id', 'mumble_id']);
        if ($server->driver !== 'mumble') {
            return array_diff_key($members, array_flip($links->pluck('remote_id')->all()));
        }
        $names = array_flip($links->pluck('remote_id')->all());
        $ids = array_flip($links->pluck('mumble_id')->filter()->all());
        return array_filter($members, fn ($m) => !isset($ids[$m['id']]) && !isset($names[$m['name']]));
    }

    public static function choice(array $member, string $role): string
    {
        return base64_encode(json_encode([$member['id'], $member['name'], $role], JSON_THROW_ON_ERROR));
    }

    public function due(Server $server): ?int
    {
        $active = $this->automatic ? $server->automaticCleanup() : !empty($server->policy['unlinked']);
        if (!$server->enabled || !$active || $server->mode() === 'preview'
            || ($server->mode() === 'grant' && empty($server->policy['until']))) {
            return null;
        }
        return max($this->approved, $server->policy['until'] ?? 0, $server->policy['since'] ?? 0) + $server->grace();
    }

    public static function memberLock(Server $server, string $member): string
    {
        return 'connectors:member:'.$server->id.':'.hash('sha256', $member);
    }

    public static function process(Server $server): bool
    {
        if (!$server->enabled || $server->mode() !== 'normal'
            || (!$server->automaticCleanup() && empty($server->policy['unlinked']))) {
            return true;
        }
        // A Force Sync may overlap the scheduled run. Never reconcile two snapshots at once.
        try {
            return Cache::lock('connectors:cleanup:'.$server->id, 900)->get(function () use ($server) {
                return self::reconcile($server);
            });
        } catch (Throwable $e) {
            return false;
        }
    }

    private static function reconcile(Server $server): bool
    {
        $auto = $server->automaticCleanup();
        $jobs = $server->cleanups()->orderBy('id')->get();
        $due = fn ($job) => ($time = $job->due($server)) !== null && $time <= now()->timestamp;
        if (!$auto && !$jobs->contains($due)) {
            return true;
        }

        // Complete all pages before starting timers or acting on any members.
        try {
            $members = self::unlinked($server);
        } catch (Throwable $e) {
            $server->cleanups()->whereKey($jobs->filter($due)->modelKeys())->update(['failed' => true]);
            return false;
        }
        if ($auto) {
            // The roster can take several pages. A settings change during the read
            // must not leave new timers behind on a server that opted out.
            $current = DB::transaction(function () use ($server, $members, $jobs) {
                $current = Server::lockForUpdate()->find($server->id);
                if (!$current || !$current->enabled || !$current->automaticCleanup()
                    || $current->mode() !== 'normal' || $current->policy !== $server->policy
                    || $current->bindings !== $server->bindings) {
                    return false;
                }
                self::discover($server, $members, $jobs);
                return true;
            });
            if (!$current) {
                return false;
            }
            $jobs = $server->cleanups()->orderBy('failed')->orderBy('id')->get();
        }

        $ok = true;
        foreach ($jobs->filter($due) as $job) {
            try {
                Cache::lock(self::memberLock($server, $job->member), 90)->block(1, function () use ($job, $server, $members) {
                    $current = $server->fresh();
                    $live = $job->fresh();
                    if (!$current || !$live || $current->mode() !== 'normal'
                        || ($due = $live->due($current)) === null || $due > now()->timestamp) {
                        return;
                    }
                    $member = $members[$live->member] ?? null;
                    $links = $current->links()->where('remote_id', $live->member);
                    if ($current->driver === 'mumble') {
                        $links = $current->links()->where(fn ($q) => $q->where('mumble_id', $live->member)
                            ->orWhere('remote_id', $live->name));
                    }
                    // Manual approvals always stay limited to bindings. An automatic
                    // grant must be in scope both at discovery and at execution.
                    $all = $live->automatic && $server->allDiscordRoles() && $current->allDiscordRoles();
                    if ($member && ($live->automatic || $member['name'] === $live->name)
                        && in_array($live->role, $member['roles'], true)
                        && ($all || in_array($live->role, $current->boundRoles(), true)) && !$links->exists()) {
                        $current->adapter()->revokeUnlinked($current, $member, $live->role);
                    }
                    $live->delete();
                });
            } catch (Throwable $e) {
                $job->update(['failed' => true]);
                $ok = false;
                if ($server->driver === 'discord' && $e->getCode() === 429) {
                    // Leave remaining work queued for the next pass.
                    break;
                }
            }
        }
        return $ok;
    }

    private static function discover(Server $server, array $members, Collection $jobs): void
    {
        // Discord IDs are stable across nickname changes. Each role has its own clock.
        $existing = [];
        $stale = [];
        foreach ($jobs as $job) {
            $member = $members[$job->member] ?? null;
            if ($job->automatic && (!$member || !in_array($job->role, $member['roles'], true))) {
                $stale[] = $job->id;
                continue;
            }
            $existing[$job->member][$job->role] = true;
            if ($job->automatic && $job->name !== $member['name']) {
                $job->update(['name' => $member['name']]);
            }
        }
        foreach (array_chunk($stale, 500) as $ids) {
            $server->cleanups()->whereKey($ids)->delete();
        }

        $rows = [];
        $now = now()->timestamp;
        foreach ($members as $member) {
            foreach ($member['roles'] as $role) {
                if (!isset($existing[$member['id']][$role])) {
                    $rows[] = ['server_id' => $server->id, 'member' => $member['id'], 'name' => $member['name'],
                        'role' => $role, 'approved' => $now, 'automatic' => true];
                }
            }
        }
        foreach (array_chunk($rows, 100) as $batch) {
            // A concurrent manual approval keeps its original timestamp and source.
            self::upsert($batch, ['server_id', 'member', 'role'], ['member']);
        }
    }
}
