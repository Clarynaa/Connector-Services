<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use SeatPlugins\ConnectorServices\{Link, Server};

class Discord extends OAuth
{
    public const AUTO_ROLES = true;
    public const ICON = 'fab fa-discord';
    public const AUTHORIZE = 'https://discord.com/oauth2/authorize';
    public const TOKEN = 'https://discord.com/api/oauth2/token';
    public const SCOPE = 'identify guilds.join';
    private const API = 'https://discord.com/api/v10';

    public function targetPattern(): string { return '/^[1-9][0-9]{15,19}$/D'; }
    public function rolePattern(): string { return $this->targetPattern(); }

    public function roleInventory(Server $server): array
    {
        $url = self::API."/guilds/{$server->target}/roles";
        $roles = $this->json($this->http()->withToken($server->credentials['token'], 'Bot')->get($url));
        $this->check(array_is_list($roles) && !empty($roles));
        $inventory = [];
        foreach ($roles as $role) {
            $this->check(is_string($role['id'] ?? null) && preg_match($this->rolePattern(), $role['id'])
                && is_string($role['name'] ?? null));
            $inventory[$role['id']] = $role;
        }
        return $inventory;
    }

    public function provision(Server $server, string $name, ?string $existing): string
    {
        $url = self::API."/guilds/{$server->target}/roles";
        $bot = $this->http()->withToken($server->credentials['token'], 'Bot');
        $this->check(!in_array(mb_strtolower($name), ['@everyone', '@here'], true));
        $data = $this->json($existing
            ? $bot->patch("$url/$existing", ['name' => $name])
            : $bot->post($url, ['name' => $name, 'permissions' => '0', 'mentionable' => false]));
        $this->check(is_string($data['id'] ?? null) && preg_match($this->rolePattern(), $data['id'])
            && $data['id'] !== (string) $server->target && empty($data['managed'])
            && (!$existing || $existing === $data['id']));
        return $data['id'];
    }

    /**
     * Resolve explicit names once, using the configured guild. These bindings
     * manage membership only. They never enter the squad-role ownership table.
     */
    public function resolveBindings(Server $server, array $rows): array
    {
        $lookup = [];
        $labels = collect($server->bindings)->whereNotNull('label')->pluck('label', 'role');
        foreach ($rows as $key => &$row) {
            if (!empty($row['auto']) || blank($row['role'] ?? null)) {
                continue;
            }
            $value = trim($row['role']);
            if (preg_match($this->rolePattern(), $value)) {
                if ($value === (string) $server->target) {
                    $this->invalidBinding($key, 'discord_protected', $value);
                }
                $row['role'] = $value;
                if (isset($labels[$value])) {
                    $row['label'] = $labels[$value];
                }
                continue;
            }
            $folded = mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
            if (in_array($folded, ['@everyone', '@here'], true)) {
                $this->invalidBinding($key, 'discord_protected', $value);
            }
            $lookup[$folded][] = $key;
        }
        unset($row);
        if (!$lookup) {
            return $rows;
        }

        $lock = 'connectors:roles:'.($server->id ?? 'discord-new-'.$server->target);
        return Cache::lock($lock, 600)->block(4, function () use ($server, $lookup, $rows) {
            $names = [];
            foreach ($this->roleInventory($server) as $role) {
                $names[mb_convert_case(trim($role['name']), MB_CASE_FOLD, 'UTF-8')][] = $role;
            }
            $resolved = [];
            // Validate the entire list before making the first remote write.
            foreach ($lookup as $name => $keys) {
                $matches = $names[$name] ?? [];
                $value = trim($rows[$keys[0]]['role']);
                if (count($matches) > 1) {
                    $this->invalidBinding($keys[0], 'discord_duplicate', $value);
                }
                if (!$matches) {
                    foreach ($keys as $key) {
                        if (empty($rows[$key]['create'])) {
                            $this->invalidBinding($key, 'discord_missing', $value);
                        }
                    }
                    continue;
                }
                $match = $matches[0];
                if (!empty($match['managed']) || $match['id'] === (string) $server->target) {
                    $this->invalidBinding($keys[0], 'discord_protected', $value);
                }
                $resolved[$name] = $match['id'];
            }
            foreach ($lookup as $name => $keys) {
                $label = trim($rows[$keys[0]]['role']);
                $id = $resolved[$name] ?? $this->provision($server, $label, null);
                foreach ($keys as $key) {
                    $rows[$key]['role'] = $id;
                    $rows[$key]['label'] = $label;
                }
            }
            return $rows;
        });
    }

    private function invalidBinding(int|string $key, string $reason, string $name): never
    {
        throw ValidationException::withMessages([
            "bindings.$key.role" => __("connectors::ui.$reason", ['name' => $name]),
        ]);
    }

    public function identify(Server $server, string $code): array
    {
        $token = $this->exchange($server, $code);
        $user = $this->json($this->http()->withToken($token)->get(self::API.'/users/@me'));
        $this->check((bool) preg_match($this->targetPattern(), $user['id'] ?? ''));
        return [$user['id'], $token];
    }

    public function roster(Server $server, array $roles): array
    {
        $members = [];
        $after = '0';
        $base = self::API."/guilds/{$server->target}";
        $get = fn ($path, $params = []) => $this->json($this->http()
            ->withToken($server->credentials['token'], 'Bot')->get($base.$path, $params));
        $owner = $get('')['owner_id'] ?? null;
        $this->check(is_string($owner));
        $inventory = $this->roleInventory($server);
        $roles = array_filter($roles, fn ($id) => isset($inventory[$id]) && empty($inventory[$id]['managed'])
            && $id !== (string) $server->target);
        do {
            $page = $get('/members', ['limit' => 1000, 'after' => $after]);
            $this->check(array_is_list($page));
            $last = $after;
            foreach ($page as $row) {
                $user = $row['user'] ?? [];
                $id = $user['id'] ?? '';
                $this->check(is_string($id) && preg_match($this->targetPattern(), $id) && is_array($row['roles'] ?? null));
                $after = $id;
                if ($id === $owner || !empty($user['bot']) || !empty($user['system']) || !empty($row['pending'])) {
                    continue;
                }
                $members[$id] = ['id' => $id, 'name' => $row['nick'] ?? $user['username'] ?? $id,
                    'roles' => array_values(array_intersect($roles, $row['roles']))];
            }
            $this->check(count($page) < 1000 || $last !== $after);
        } while (count($page) === 1000);
        return $members;
    }

    public function synchronize(Server $server, Link $link, array $roles): ?string
    {
        $url = self::API."/guilds/{$server->target}/members/{$link->remote_id}";
        $bot = fn () => $this->http()->withToken($server->credentials['token'], 'Bot');
        if (!$link->removing && $link->secret) {
            $this->check($bot()->put($url, ['access_token' => $link->secret])->successful());
            $link->update(['secret' => null]);
        }

        $response = $bot()->get($url);
        if ($response->status() === 429) {
            throw new \RuntimeException('Discord rate limit', 429);
        }
        if ($link->removing && $response->json('code') === 10007) {
            return null; // Unknown Member
        }
        $member = $this->json($response);
        $this->check(is_array($member['roles'] ?? null));
        $removalDenied = false;
        foreach ($this->changes($link, $roles) as [$role, $add]) {
            // changes() orders removals before grants. Finish independent
            // removals, but withhold new access until cleanup succeeds.
            if ($add && $removalDenied) {
                break;
            }
            if (in_array($role, $member['roles'], true) === $add) {
                continue;
            }
            $result = $bot()->send($add ? 'PUT' : 'DELETE', "$url/roles/$role");
            if ($result->status() === 429) {
                throw new \RuntimeException('Discord rate limit', 429);
            }
            if (!$add && $result->status() === 403) {
                $removalDenied = true;
                continue;
            }
            $this->check($result->successful() || (!$add && $result->json('code') === 10011));
        }
        // Preserve the link and managed role journal for the next scheduled retry.
        $this->check(!$removalDenied);
        return $member['nick'] ?? '';
    }

    public function rename(Server $server, Link $link, string $name): void
    {
        $url = self::API."/guilds/{$server->target}/members/{$link->remote_id}";
        $result = $this->http()->withToken($server->credentials['token'], 'Bot')
            ->patch($url, ['nick' => $name]);
        if ($result->status() === 403) {
            throw new \RuntimeException('Discord denied nickname change', 403);
        }
        $this->check(($this->json($result)['nick'] ?? null) === $name);
    }
}
