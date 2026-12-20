<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use Illuminate\Support\Facades\Cache;
use SeatPlugins\ConnectorServices\{Link, Server};

class Slack extends OAuth
{
    public const AUTO_ROLES = true;
    public const ICON = 'fab fa-slack';
    public const AUTHORIZE = 'https://slack.com/openid/connect/authorize';
    public const TOKEN = 'https://slack.com/api/openid.connect.token';
    public const SCOPE = 'openid profile';
    public const INVITE = true;
    private const API = 'https://slack.com/api/';

    public function targetPattern(): string { return '/^T[A-Z0-9]{5,30}$/D'; }
    public function rolePattern(): string { return '/^[SCG][A-Z0-9]{5,30}$/D'; }

    public function identify(Server $server, string $code): array
    {
        $token = $this->exchange($server, $code);
        $user = $this->json($this->http()->withToken($token)->get(self::API.'openid.connect.userInfo'));
        $this->check(($user['ok'] ?? false) && ($user['https://slack.com/team_id'] ?? null) === $server->target);
        $id = $user['https://slack.com/user_id'] ?? '';
        $this->check((bool) preg_match('/^[UW][A-Z0-9]+$/D', $id));
        return [$id, null];
    }

    private function call(Server $server, string $method, array $body, array $ignore = []): array
    {
        $client = $this->http()->withToken($server->credentials['token']);
        $response = in_array($method, ['usergroups.users.list', 'usergroups.list', 'users.profile.get', 'users.list', 'conversations.members'], true)
            ? $client->get(self::API.$method, $body)
            : $client->asForm()->post(self::API.$method, $body);
        $data = $this->json($response);
        $this->check(($data['ok'] ?? false) || in_array($data['error'] ?? '', $ignore, true));
        return $data;
    }

    public function roleInventory(Server $server): array
    {
        $team = $this->call($server, 'auth.test', []);
        $this->check(($team['team_id'] ?? null) === $server->target);
        $groups = $this->call($server, 'usergroups.list', ['include_disabled' => 'true'])['usergroups'] ?? null;
        $this->check(is_array($groups) && array_is_list($groups));
        $inventory = [];
        foreach ($groups as $group) {
            $this->check(isset($group['id'], $group['name']));
            $inventory[$group['id']] = [
                'name' => $group['name'], 'managed' => !empty($group['auto_type']),
                'disabled' => !empty($group['date_delete']),
            ];
        }
        return $inventory;
    }

    public function provision(Server $server, string $name, ?string $existing): string
    {
        $args = ['name' => $name];
        $result = $existing
            ? $this->call($server, 'usergroups.update', $args + ['usergroup' => $existing])
            : $this->call($server, 'usergroups.create', $args);
        $group = $result['usergroup'] ?? [];
        $this->check(isset($group['id']) && str_starts_with($group['id'], 'S')
            && (!$existing || $existing === $group['id']) && empty($group['auto_type'])
            && ($group['team_id'] ?? $server->target) === $server->target);
        return $group['id'];
    }

    private function membership(Server $server, string $role, string $id, bool $add): void
    {
        $group = ['usergroup' => $role];
        $mapping = $server->squadRoles()->where('role', $role)->first();
        // Slack cannot empty a user group. Only pause groups we created.
        // Remember the final user across retries so enabling cannot keep a stale grant.
        if ($mapping?->paused_user) {
            $remote = $this->roleInventory($server)[$role] ?? null;
            if (!$remote && !$add) {
                return;
            }
            $this->check($remote && !$remote['managed']);
            if ($remote['disabled']) {
                if (!$add) {
                    return;
                }
                $this->call($server, 'usergroups.enable', $group);
            }
        }
        try {
            $data = $this->call($server, 'usergroups.users.list', $group, $add ? [] : ['no_such_subteam']);
            if (($data['error'] ?? null) === 'no_such_subteam') {
                return;
            }
            $members = $data['users'] ?? null;
            $this->check(is_array($members));
            $next = array_diff($members, [$mapping?->paused_user, $id]);
            if ($add) {
                $next[] = $id;
            }
            if (!$next && $members) {
                $this->check($mapping !== null);
                $mapping->update(['paused_user' => $id]);
                $this->call($server, 'usergroups.disable', $group);
                return;
            }
            if (array_diff($members, $next) || array_diff($next, $members)) {
                $this->call($server, 'usergroups.users.update', $group + ['users' => implode(',', $next)]);
            }
            if ($mapping?->paused_user) {
                $mapping->update(['paused_user' => null]);
            }
        } catch (\Throwable $e) {
            if ($add && $mapping?->paused_user) {
                $this->call($server, 'usergroups.disable', $group);
            }
            throw $e;
        }
    }

    private function pages(Server $server, string $method, array $args = []): iterable
    {
        $cursor = '';
        do {
            $page = $this->call($server, $method, $args + ['limit' => 200, 'cursor' => $cursor]);
            $this->check(is_array($page['members'] ?? null));
            yield from $page['members'];
            $last = $cursor;
            $cursor = trim($page['response_metadata']['next_cursor'] ?? '');
            $this->check(!$cursor || $cursor !== $last);
        } while ($cursor !== '');
    }

    public function roster(Server $server, array $roles): array
    {
        $this->check(($this->call($server, 'auth.test', [])['team_id'] ?? null) === $server->target);
        $members = [];
        foreach ($this->pages($server, 'users.list') as $user) {
            $id = $user['id'];
            if (!empty($user['is_bot']) || !empty($user['is_owner']) || !empty($user['deleted'])
                || !empty($user['is_app_user']) || $id === 'USLACKBOT') {
                continue;
            }
            $members[$id] = ['id' => $id, 'name' => $user['real_name'] ?? $user['name'] ?? $id, 'roles' => []];
        }
        foreach ($roles as $role) {
            if ($role[0] === 'S') {
                $ids = $this->call($server, 'usergroups.users.list', ['usergroup' => $role])['users'] ?? null;
                $this->check(is_array($ids));
            } else {
                $ids = $this->pages($server, 'conversations.members', ['channel' => $role]);
            }
            foreach ($ids as $id) {
                if (isset($members[$id])) {
                    $members[$id]['roles'][] = $role;
                }
            }
        }
        return $members;
    }

    public function synchronize(Server $server, Link $link, array $roles): ?string
    {
        $id = $link->remote_id;
        $team = $this->call($server, 'auth.test', []);
        $this->check(($team['team_id'] ?? null) === $server->target);
        foreach ($this->changes($link, $roles) as [$role, $add]) {
            if ($role[0] === 'S') {
                // Slack replaces the entire list. Serialize updates and preserve other users.
                Cache::lock("connectors:slack:{$server->target}:$role", 90)->block(3,
                    fn () => $this->membership($server, $role, $id, $add));
            } elseif ($add) {
                $this->call($server, 'conversations.invite', ['channel' => $role, 'users' => $id], ['already_in_channel']);
            } else {
                $this->call($server, 'conversations.kick', ['channel' => $role, 'user' => $id], ['not_in_channel']);
            }
        }
        return null;
    }

    public function rename(Server $server, Link $link, string $name): void
    {
        $args = ['user' => $link->remote_id];
        $current = $this->call($server, 'users.profile.get', $args);
        if (($current['profile']['display_name'] ?? null) === $name) {
            return;
        }
        $updated = $this->call($server, 'users.profile.set', $args + [
            'profile' => json_encode(['display_name' => $name], JSON_THROW_ON_ERROR),
        ]);
        $this->check(($updated['profile']['display_name'] ?? null) === $name);
    }
}
