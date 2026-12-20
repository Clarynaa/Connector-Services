<?php

namespace SeatPlugins\ConnectorServices;

use Seat\Web\Models\User;

/** Pure decision shared by previews, the CLI, joins and recurring synchronization. */
final class AccessPlan
{
    public array $losses = [];
    public array $due = [];
    public array $held = [];
    public array $wanted = [];
    public bool $pending = false;
    public bool $unlink;
    public bool $remove;
    public ?User $user;

    public function __construct(Link $link, bool $reset = false)
    {
        $server = $link->server;
        $this->user = User::find($link->user_id);
        $this->unlink = $reset || $link->removing || !$this->user || !$server->joinable($this->user);
        if (!$this->unlink) {
            $this->wanted = $server->rolesFor($this->user, null, $this->pending);
        }
        $now = now()->timestamp;
        $mode = $server->mode();
        $grace = $server->grace();
        $this->remove = false;
        // A requested reset or a previously started remote cleanup is already final.
        if ($this->unlink) {
            $this->due['account'] = $this->deadline($link, 'account', $now, $reset || $link->removing ? 0 : $grace);
            $this->remove = $mode === 'normal' && $this->due['account'] <= $now;
        }
        foreach (array_diff($link->managed, $this->wanted) as $role) {
            $key = 'role:'.$role;
            $this->due[$key] = $this->unlink ? $this->due['account'] : $this->deadline($link, $key, $now, $grace);
            if ($mode !== 'normal' || $this->due[$key] > $now) {
                $this->held[] = $role;
            }
        }
    }

    private function deadline(Link $link, string $key, int $now, int $grace): ?int
    {
        $server = $link->server;
        if ($server->mode() === 'preview') {
            return null;
        }
        if ($server->mode() === 'grant') {
            // Grace begins after protection ends, even if a prior attempt had a timer.
            $until = $server->policy['until'] ?? null;
            return $until ? $until + $grace : null;
        }
        $start = max($link->losses[$key] ?? $now, $server->policy['since'] ?? 0, $server->policy['until'] ?? 0);
        $this->losses[$key] = $start;
        return $start + $grace;
    }
}
