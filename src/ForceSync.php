<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Contracts\Queue\{ShouldBeUnique, ShouldQueue};
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Bus\Queueable;
use Illuminate\Support\Facades\{Artisan, Cache};
use Throwable;

class ForceSync implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, Queueable;

    public int $tries = 1;
    public int $uniqueFor = 1800;

    public function __construct(public int $serverId, public string $mode)
    {
        $this->onQueue('high');
    }

    public function uniqueId(): string
    {
        return (string) $this->serverId;
    }

    public function handle(): void
    {
        $server = Server::find($this->serverId);
        if (!$server || $server->mode() !== $this->mode || $this->mode === 'preview') {
            $this->status('skipped');
            return;
        }
        $this->status('running');
        $result = Artisan::call('connector-services:sync', ['--server' => (string) $this->serverId]);
        $this->status($result === 0 ? 'complete' : 'failed');
    }

    public function failed(?Throwable $e): void
    {
        $this->status('failed');
    }

    private function status(string $status): void
    {
        Cache::put('connectors:force:'.$this->serverId, [$status, now()->utc()->format('Y-m-d H:i')], 86400);
    }
}
