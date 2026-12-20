<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use SeatPlugins\ConnectorServices\{Link, Server};

abstract class Driver
{
    public const ICON = 'fas fa-comments';
    public const SECRETS = ['token'];
    public const FIELDS = [];
    public const INVITE = false;
    public const AUTO_ROLES = false;

    /** Keyed by the remote role ID or root group name. */
    public function roleInventory(Server $server): array
    {
        throw new RuntimeException('Unsupported platform');
    }

    public function provision(Server $server, string $name, ?string $existing): string
    {
        throw new RuntimeException('Unsupported platform');
    }

    abstract public function targetPattern(): string;
    abstract public function rolePattern(): string;
    /** Return visible human accounts and the bound grants currently held. */
    abstract public function roster(Server $server, array $roles): array;

    public function revokeUnlinked(Server $server, array $member, string $role): void
    {
        // This detached record contains exactly one approved role. No user link is created.
        $record = new Link(['remote_id' => $member['id'], 'managed' => [$role], 'removing' => true]);
        $this->synchronize($server, $record, []);
    }

    abstract public function synchronize(Server $server, Link $link, array $roles): ?string;

    abstract public function rename(Server $server, Link $link, string $name): void;

    protected function http(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(10);
    }

    protected function check(bool $condition): void
    {
        if (!$condition) {
            throw new RuntimeException('Connector request rejected');
        }
    }

    protected function json(Response $response): array
    {
        $this->check($response->successful() && is_array($response->json()));
        return $response->json();
    }

    protected function changes(Link $link, array $roles): iterable
    {
        foreach (array_diff($link->actionable(), $roles) as $role) {
            yield [$role, false];
        }
        foreach ($roles as $role) {
            yield [$role, true];
        }
    }
}
