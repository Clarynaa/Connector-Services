<?php

namespace SeatPlugins\ConnectorServices;

use Illuminate\Console\Command;

class SyncCommand extends Command
{
    protected $signature = 'connector-services:sync
        {--server= : Restrict to one connector ID}
        {--link= : Restrict to one linked account ID}
        {--preview : List proposed roles and names without syncing or contacting providers}
        {--test-name : Sync roles and name for one eligible --link even if automatic naming is off}';
    protected $description = 'Reconcile SeAT communications access, squad roles and names';

    public function handle(Synchronizer $sync): int
    {
        $links = Link::query();
        foreach (['server' => 'server_id', 'link' => 'id'] as $option => $column) {
            $id = $this->option($option);
            if ($id !== null || $this->input->hasParameterOption("--$option")) {
                if ($id === null || !preg_match('/^[1-9][0-9]*$/D', $id)) {
                    $this->error("Provide a positive ID for --$option.");
                    return self::INVALID;
                }
                $links->where($column, $id);
            }
        }
        if ($this->option('server') && !Server::whereKey($this->option('server'))->exists()) {
            $this->error('No matching connector server.');
            return self::FAILURE;
        }
        $test = $this->option('test-name');
        if ($test && (!$this->option('link') || $this->option('preview'))) {
            $this->error('Use --test-name with a single --link=ID and without --preview.');
            return self::INVALID;
        }

        $failed = $count = 0;
        // Create groups even when no pilots have linked yet. A single-link
        // run limits provisioning to the eligible pilot's selected squads.
        $prepared = !$this->option('link');
        if ($prepared) {
            $servers = Server::where('enabled', true)
                ->when($this->option('server'), fn ($q, $id) => $q->whereKey($id));
            foreach ($servers->lazyById() as $server) {
                if (($this->option('preview') || $server->mode() === 'preview') && ($server->automaticCleanup() || !empty($server->policy['unlinked']))) {
                    foreach ($server->cleanups()->lazyById() as $job) {
                        $due = $job->due($server);
                        $this->output->writeln("server={$server->id} unlinked={$job->member} revoke role:{$job->role} "
                            .($due ? gmdate('c', $due) : 'held'), \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                    }
                }
                if (!$this->option('preview') && !Cleanup::process($server)) {
                    $this->warn("Server {$server->id} — unlinked role cleanup incomplete.");
                    $failed++;
                }
                if (!$server->hasAutoRoles()) {
                    continue;
                }
                if ($this->option('preview') || $server->mode() === 'preview') {
                    foreach (RoleProvisioner::targets($server) as $id => $name) {
                        $this->output->writeln("server={$server->id} squad=$id role=$name",
                            \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                    }
                } elseif (!app(RoleProvisioner::class)->sync($server)) {
                    $this->warn("Server {$server->id} — check role names and provider permissions.");
                    $failed++;
                } else {
                    $this->info("Server {$server->id} — squad roles synced.");
                }
            }
        }
        foreach ($links->lazyById(100) as $link) {
            $count++;
            $server = $link->server;
            if ($this->option('preview') || $server->mode() === 'preview') {
                if ($test) {
                    $this->error('Preview mode prevents writes.');
                    return self::FAILURE;
                }
                $plan = new AccessPlan($link);
                $user = $plan->user;
                $eligible = !$plan->unlink;
                if (!$prepared && $eligible && $server->hasAutoRoles()) {
                    foreach (RoleProvisioner::targets($server, $server->memberSquads($user)) as $id => $role) {
                        $this->output->writeln("server={$server->id} squad=$id role=$role",
                            \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                    }
                }
                $name = $eligible
                    ? ($server->pilotName($user) ?? 'missing main or corporation data') : 'ineligible';
                $mode = $server->sync_names ? 'on' : 'off';
                $this->output->writeln("link={$link->id} server={$server->id} {$server->name} user={$link->user_id} auto=$mode  $name",
                    \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                foreach ($plan->due as $key => $time) {
                    $this->output->writeln("  revoke $key ".($time ? gmdate('c', $time) : 'held'),
                        \Symfony\Component\Console\Output\OutputInterface::OUTPUT_RAW);
                }
                continue;
            }
            if (!$sync->run($link, testName: $test, prepared: $prepared)) {
                $reason = $link->fresh()?->name_error;
                $this->warn("Link {$link->id} — ".($reason ? __("connectors::ui.$reason") : 'Check access, sync log and role permissions.'));
                $failed++;
            } elseif ($this->option('link')) {
                $this->info("Link {$link->id} synced.");
            }
        }
        if (!$count && $this->option('link')) {
            $this->error('No matching link.');
            return self::FAILURE;
        }
        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
