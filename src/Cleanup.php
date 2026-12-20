<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Throwable;

/** One explicit, cancellable removal from an account with no SeAT link. */
class Cleanup extends Model
{
    protected $table = 'connector_cleanups';
    protected $guarded = ['id'];
    public $timestamps = false;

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
        if (!$server->enabled || empty($server->policy['unlinked']) || $server->mode() === 'preview'
            || ($server->mode() === 'grant' && empty($server->policy['until']))) {
            return null;
        }
        return max($this->approved, $server->policy['until'] ?? 0, $server->policy['since'] ?? 0) + $server->grace();
    }

    public static function process(Server $server): bool
    {
        if (!$server->enabled || $server->mode() !== 'normal' || empty($server->policy['unlinked'])) {
            return true;
        }
        $jobs = $server->cleanups()->get()->filter(fn ($job) => $job->due($server) <= now()->timestamp);
        if ($jobs->isEmpty()) {
            return true;
        }
        try {
            $members = self::unlinked($server);
        } catch (Throwable $e) {
            $server->cleanups()->whereKey($jobs->modelKeys())->update(['failed' => true]);
            return false;
        }
        $ok = true;
        foreach ($jobs as $job) {
            try {
                Cache::lock('connectors:cleanup:'.$job->id, 120)->block(1, function () use ($job, $server, $members) {
                    $current = $server->fresh();
                    if (!$current || !$job->fresh() || $current->mode() !== 'normal'
                        || ($due = $job->due($current)) === null || $due > now()->timestamp) {
                        return;
                    }
                    $member = $members[$job->member] ?? null;
                    $links = $current->links()->where('remote_id', $job->member);
                    if ($current->driver === 'mumble') {
                        $links = $current->links()->where(fn ($q) => $q->where('mumble_id', $job->member)
                            ->orWhere('remote_id', $job->name));
                    }
                    if ($member && $member['name'] === $job->name && in_array($job->role, $member['roles'], true)
                        && in_array($job->role, $current->boundRoles(), true) && !$links->exists()) {
                        $current->adapter()->revokeUnlinked($current, $member, $job->role);
                    }
                    $job->delete();
                });
            } catch (Throwable $e) {
                $job->update(['failed' => true]);
                $ok = false;
            }
        }
        return $ok;
    }
}
