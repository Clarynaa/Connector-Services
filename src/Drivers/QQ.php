<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use SeatPlugins\ConnectorServices\{Link, Server};

class QQ extends Driver
{
    public const ICON = 'fab fa-qq';
    public const INVITE = true;

    public function targetPattern(): string { return '/^[1-9][0-9]{4,14}$/D'; }
    public function rolePattern(): string { return '/^(admin|title:[\pL\pN _-]{1,6})$/uD'; }

    private function call(Server $server, string $action, array $args): array
    {
        $base = rtrim((string) config('connector-services.onebot'), '/');
        $this->check(str_starts_with($base, 'https://') || preg_match('~^http://127\.0\.0\.1[:/]~', $base));
        $result = $this->json($this->http()->withToken($server->credentials['token'])->post("$base/$action", $args));
        $this->check(($result['retcode'] ?? null) === 0);
        return $result['data'] ?? [];
    }

    public function challenge(Server $server, string $id, string $code): void
    {
        $this->member($server, $id);
        $this->call($server, 'send_private_msg', [
            'user_id' => (int) $id,
            'message' => __('connectors::ui.otp_message', ['code' => $code]),
        ]);
    }

    private function member(Server $server, string $id): array
    {
        $member = $this->call($server, 'get_group_member_info', [
            'group_id' => (int) $server->target, 'user_id' => (int) $id, 'no_cache' => true,
        ]);
        $this->check((string) ($member['user_id'] ?? '') === $id && isset($member['role']));
        return $member;
    }

    public function roster(Server $server, array $roles): array
    {
        $list = $this->call($server, 'get_group_member_list', ['group_id' => (int) $server->target, 'no_cache' => true]);
        $this->check(!empty($list) && array_is_list($list));
        $members = [];
        foreach ($list as $row) {
            $id = (string) ($row['user_id'] ?? '');
            if (!preg_match($this->targetPattern(), $id) || ($row['role'] ?? '') === 'owner') {
                continue;
            }
            $grants = ($row['role'] ?? '') === 'admin' ? ['admin'] : [];
            if (!empty($row['title'])) {
                $grants[] = 'title:'.$row['title'];
            }
            $members[$id] = ['id' => $id, 'name' => ($row['card'] ?? '') ?: ($row['nickname'] ?? $id),
                'roles' => array_values(array_intersect($roles, $grants))];
        }
        return $members;
    }

    public function revokeUnlinked(Server $server, array $member, string $role): void
    {
        $remote = $this->member($server, $member['id']);
        $args = ['group_id' => (int) $server->target, 'user_id' => (int) $member['id']];
        if ($remote['role'] === 'owner') {
            return;
        }
        if ($role === 'admin' && $remote['role'] === 'admin') {
            $this->call($server, 'set_group_admin', $args + ['enable' => false]);
        } elseif (str_starts_with($role, 'title:') && $role === 'title:'.($remote['title'] ?? '')) {
            $this->call($server, 'set_group_special_title', $args + ['special_title' => '', 'duration' => -1]);
        }
    }

    public function synchronize(Server $server, Link $link, array $roles): ?string
    {
        $args = ['group_id' => (int) $server->target, 'user_id' => (int) $link->remote_id];
        if ($link->removing) {
            // A former member can have no group privileges. Verify absence with a
            // successful full listing, since an info error could be a bot outage.
            $members = $this->call($server, 'get_group_member_list', ['group_id' => $args['group_id']]);
            $this->check(!empty($members) && array_is_list($members));
            if (!collect($members)->contains('user_id', $link->remote_id)) {
                return null;
            }
        }
        $member = $this->member($server, $link->remote_id);
        if (in_array('admin', $link->actionable(), true)) {
            $admin = in_array('admin', $roles, true);
            if (($member['role'] ?? '') !== 'owner' && ($member['role'] === 'admin') !== $admin) {
                $this->call($server, 'set_group_admin', $args + ['enable' => $admin]);
            }
        }
        $title = fn ($list) => collect($list)->first(fn ($role) => str_starts_with($role, 'title:'));
        if ($title($link->actionable()) && !$title($link->held)) {
            $name = substr((string) $title($roles), 6);
            if ($server->mode() === 'grant' && !empty($member['title'])) {
                return $member['card'] ?? '';
            }
            if (($member['title'] ?? '') !== $name) {
                $this->call($server, 'set_group_special_title', $args + ['special_title' => $name, 'duration' => -1]);
            }
        }
        return $member['card'] ?? '';
    }

    public function rename(Server $server, Link $link, string $name): void
    {
        $this->call($server, 'set_group_card', [
            'group_id' => (int) $server->target, 'user_id' => (int) $link->remote_id, 'card' => $name,
        ]);
    }
}
