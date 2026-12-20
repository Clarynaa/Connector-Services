<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Seat\Web\Models\User;
use SeatPlugins\ConnectorServices\Drivers\{Discord, Mumble, QQ, Slack, Driver};

class Server extends Model
{
    public const DRIVERS = [
        'discord' => Discord::class,
        'slack' => Slack::class,
        'qq' => QQ::class,
        'mumble' => Mumble::class,
    ];

    protected $table = 'connector_servers';
    protected $guarded = ['id'];
    protected $hidden = ['credentials'];
    protected $casts = ['policy' => 'array', 'enabled' => 'boolean', 'sync_names' => 'boolean', 'bindings' => 'array', 'credentials' => 'encrypted:array'];

    public function mode(): string
    {
        $mode = $this->policy['mode'] ?? 'normal';
        $until = $this->policy['until'] ?? null;
        if ($mode === 'grant' && $until && now()->timestamp >= $until) {
            return 'normal';
        }
        return $mode;
    }

    public function grace(): int
    {
        return 60 * (int) ($this->policy['minutes'] ?? 0);
    }

    public function automaticCleanup(): bool
    {
        return $this->driver === 'discord' && ($this->policy['auto_unlinked'] ?? false) === true;
    }

    public function allDiscordRoles(): bool
    {
        return $this->automaticCleanup() && ($this->policy['all_roles'] ?? false) === true;
    }

    public function cleanups(): HasMany
    {
        return $this->hasMany(Cleanup::class);
    }

    public function boundRoles(): array
    {
        $manual = collect($this->bindings)->pluck('role')->filter()->all();
        $auto = collect($this->bindings)->where('auto', true)->pluck('squad');
        $ids = $auto->isEmpty() ? [] : $this->squadRoles()->whereIn('squad_id', $auto)
            ->where('failed', false)->pluck('role')->filter()->all();
        return array_values(array_unique(array_merge($manual, $ids)));
    }

    public function links(): HasMany
    {
        return $this->hasMany(Link::class);
    }

    public function adapter(): Driver
    {
        return app(self::DRIVERS[$this->driver]);
    }

    public function visible(User $user): bool
    {
        return $this->enabled && $user->active && Access::allows($user, "view_{$this->id}");
    }

    public function joinable(User $user): bool
    {
        return $this->visible($user) && Access::allows($user, "join_{$this->id}");
    }

    public function pilotName(User $user): ?string
    {
        if (!$user->main_character_id) {
            return null;
        }
        // In SeAT 5 the current corporation lives on the affiliation record.
        $pilot = DB::table('character_infos as ch')
            ->join('character_affiliations as a', 'a.character_id', '=', 'ch.character_id')
            ->join('corporation_infos as c', 'c.corporation_id', '=', 'a.corporation_id')
            ->where('ch.character_id', $user->main_character_id)
            ->first(['ch.name', 'c.ticker']);
        $ticker = trim((string) $pilot?->ticker);
        $name = trim((string) $pilot?->name);
        if ($ticker === '' || $name === '') {
            return null;
        }
        $full = "[$ticker] $name";
        return $this->driver === 'discord' ? rtrim(mb_substr($full, 0, 32)) : $full;
    }

    public function openUrl(Link $link): ?string
    {
        return match ($this->driver) {
            'discord' => 'https://discord.com/channels/'.$this->target,
            'slack' => 'https://app.slack.com/client/'.$this->target,
            'mumble' => 'mumble://'.rawurlencode($link->remote_id).'@'.$this->credentials['address'].'/',
            default => $this->credentials['invite'] ?? null,
        };
    }

    public function squadRoles(): HasMany
    {
        return $this->hasMany(SquadRole::class);
    }

    public function hasAutoRoles(): bool
    {
        return collect($this->bindings)->contains('auto', true);
    }

    public function memberSquads(User $user): array
    {
        return DB::table('squad_member')->join('squads', 'squads.id', '=', 'squad_member.squad_id')
            ->where('squad_member.user_id', $user->id)->pluck('squads.id')->all();
    }

    public function rolesFor(User $user, ?array $squads = null, bool &$pending = false): array
    {
        $squads ??= $this->memberSquads($user);
        $mapped = $this->hasAutoRoles()
            ? $this->squadRoles()->whereIn('squad_id', $squads)->get()->keyBy('squad_id') : [];
        $roles = [];
        foreach ($this->bindings as $row) {
            if ($row['squad'] !== 0 && !in_array($row['squad'], $squads)) {
                continue;
            }
            if (!empty($row['auto'])) {
                $mapping = $mapped[$row['squad']] ?? null;
                if (!$mapping?->role || $mapping->failed) {
                    $pending = true;
                }
                if ($mapping?->role) {
                    $roles[] = $mapping->role;
                }
            } else {
                $roles[] = $row['role'];
            }
        }
        return array_values(array_unique($roles));
    }
}
