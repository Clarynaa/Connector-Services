<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Console\Command;
use Throwable;

class MumbleCheckCommand extends Command
{
    protected $signature = 'connector-services:mumble-check {--server= : Local SeAT connector ID}';
    protected $description = 'Read Mumble root groups without changing links, registrations or ACLs';

    public function handle(): int
    {
        $servers = Server::where('driver', 'mumble');
        $id = $this->option('server');
        if ($id !== null || $this->input->hasParameterOption('--server')) {
            if (!is_string($id) || !preg_match('/^[1-9][0-9]*$/D', $id)) {
                $this->error('Provide a positive SeAT connector ID.');
                return self::INVALID;
            }
            $servers->whereKey($id);
        } else {
            $servers->where('enabled', true);
        }
        $count = $failures = 0;
        foreach ($servers->lazyById() as $server) {
            $count++;
            $driver = 'unknown';
            try {
                $adapter = $server->adapter();
                $driver = $adapter->transport();
                $groups = count($adapter->roleInventory($server));
                $this->info("Mumble connector {$server->id} ($driver): read $groups root groups.");
            } catch (Throwable $e) {
                $failures++;
                $this->error("Mumble connector {$server->id} ($driver): failed. Check Ice connectivity, secret and virtual server ID.");
            }
        }
        if (!$count) {
            $this->error('No matching Mumble connector. Use --server=ID to check a disabled connector.');
        }
        return $count && !$failures ? self::SUCCESS : self::FAILURE;
    }
}
