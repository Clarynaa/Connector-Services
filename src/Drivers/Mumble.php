<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use Illuminate\Support\Facades\Cache;
use SeatPlugins\ConnectorServices\{Link, Server};
use SeatPlugins\ConnectorServices\Mumble\{IceConnection, NativeClient};
use Symfony\Component\Process\Process;

class Mumble extends Driver
{
    public const AUTO_ROLES = true;
    public const ICON = 'fas fa-headset';
    public const FIELDS = ['address'];

    public function targetPattern(): string { return '/^[1-9][0-9]{0,8}$/D'; }
    public function rolePattern(): string { return '/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/D'; }

    public function roleInventory(Server $server): array
    {
        $names = $this->request($server, ['groups' => true]);
        $this->check(is_array($names) && array_is_list($names));
        return collect($names)->mapWithKeys(fn ($name) => [$name => ['name' => $name]])->all();
    }

    public function provision(Server $server, string $name, ?string $existing): string
    {
        $this->check(!$existing && str_starts_with($name, 'seat_') && preg_match($this->rolePattern(), $name));
        $result = $this->request($server, ['create_group' => $name]);
        $this->check(($result['name'] ?? null) === $name);
        return $name;
    }

    public function roster(Server $server, array $roles): array
    {
        $rows = $this->request($server, ['roster' => true]);
        $this->check(is_array($rows));
        $members = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            if ((int) $id > 0) {
                $members[$id] = ['id' => $id, 'name' => $row['name'],
                    'roles' => array_values(array_intersect($roles, $row['roles']))];
            }
        }
        return $members;
    }

    public function revokeUnlinked(Server $server, array $member, string $role): void
    {
        $this->request($server, ['unassign' => $role, 'uid' => (int) $member['id'], 'name' => $member['name']]);
    }

    public function synchronize(Server $server, Link $link, array $roles): ?string
    {
        $result = $this->request($server, $this->registration($link) + ['roles' => $roles]);
        if ($link->removing) {
            return null;
        }
        // Persist the stable registration ID before changing the login. A retry can
        // recover by ID even if the process stops after the Ice write.
        $link->update(['mumble_id' => $result['uid'], 'remote_id' => $result['name']]);
        return $result['name'];
    }

    public function rename(Server $server, Link $link, string $name): void
    {
        $result = $this->request($server, $this->registration($link) + ['rename' => $name]);
        $this->check($result['name'] === $name && $result['uid'] === (int) $link->mumble_id);
        $link->update(['remote_id' => $name]);
    }

    private function registration(Link $link): array
    {
        return [
            'uid' => $link->mumble_id === null ? null : (int) $link->mumble_id,
            'name' => $link->remote_id,
            'password' => $link->secret,
            'managed' => $link->actionable(),
            'remove' => $link->removing,
        ];
    }

    public function transport(): string
    {
        $driver = config('connector-services.mumble_driver', 'auto');
        if ($driver === 'auto') {
            return IceConnection::supports((string) config('connector-services.ice_proxy')) ? 'php' : 'python';
        }
        $this->check(in_array($driver, ['php', 'python'], true));
        return $driver;
    }

    private function request(Server $server, array $payload): ?array
    {
        // Root ACL updates are read-modify-write. Serialize them across users.
        return Cache::lock('connectors:mumble:'.$server->id, 45)->block(4, function () use ($server, $payload) {
            if ($this->transport() === 'php') {
                $ice = new IceConnection(config('connector-services.ice_proxy'), $server->credentials['token'], (int) $server->target);
                return (new NativeClient($ice))->request($payload);
            }
            $process = new Process([config('connector-services.python'), __DIR__.'/../../bin/mumble.py']);
            $process->setTimeout(25);
            $process->setInput(json_encode([
                'slice' => config('connector-services.ice_slice'),
                'proxy' => config('connector-services.ice_proxy'),
                'token' => $server->credentials['token'],
                'server' => (int) $server->target,
            ] + $payload, JSON_THROW_ON_ERROR));
            $this->check($process->run() === 0);
            return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        });
    }
}
