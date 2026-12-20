<?php

namespace SeatPlugins\ConnectorServices\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use SeatPlugins\ConnectorServices\{AccessPlan, Cleanup, ForceSync, RoleProvisioner, Server};
use Throwable;

class MigrationController
{
    public function show(Request $request, Server $server)
    {
        $rows = [];
        $pending = 0;
        foreach ($server->links()->lazyById(100) as $link) {
            $plan = new AccessPlan($link->setRelation('server', $server));
            if ($plan->due) {
                $pending++;
            }
            $rows[] = [
                'user' => $plan->user?->name ?? '#'.$link->user_id,
                'remote' => $link->remote_id, 'wanted' => $plan->wanted,
                'due' => $plan->due, 'failed' => $link->failed || $plan->pending,
                'name' => !$plan->unlink && $server->mode() !== 'grant' && $server->sync_names ? $server->pilotName($plan->user) : null,
            ];
        }
        $targets = RoleProvisioner::targets($server);
        $names = collect($server->bindings)->whereNotNull('label')->pluck('label', 'role');
        foreach ($server->squadRoles()->get() as $entry) {
            if (isset($targets[$entry->squad_id]) && $entry->role) {
                $names[$entry->role] = $targets[$entry->squad_id];
            }
        }
        $label = fn ($role) => isset($names[$role]) && $names[$role] !== $role
            ? $names[$role].' ('.$role.')' : $role;
        $members = null;
        $error = false;
        if ($request->isMethod('post')) {
            try {
                $members = Cleanup::unlinked($server);
                foreach ($members as $member) {
                    foreach ($member['labels'] ?? [] as $id => $name) {
                        $names[$id] = $name;
                    }
                }
            } catch (Throwable $e) {
                $error = true;
            }
        }
        $jobs = $server->cleanups()->get();
        $last = Cache::get('connectors:force:'.$server->id);
        return response()->view('connectors::migration', compact('server', 'rows', 'pending', 'targets',
            'members', 'error', 'jobs', 'last', 'label'))->header('Cache-Control', 'private, no-store');
    }

    public function force(Server $server)
    {
        if ($server->mode() === 'preview') {
            return redirect()->route('connectors.migration', $server);
        }
        ForceSync::dispatch($server->id, $server->mode());
        return redirect()->route('connectors.migration', $server)->with('success', __('connectors::migration.queued'));
    }

    public function approve(Request $request, Server $server)
    {
        abort_unless($server->enabled && !$server->automaticCleanup() && !empty($server->policy['unlinked']) && $server->mode() !== 'preview', 403);
        $selections = $request->input('selections');
        abort_unless($request->boolean('confirm') && is_array($selections) && count($selections) > 0
            && count($selections) <= 200 && count(array_filter($selections, 'is_string')) === count($selections), 422);
        try {
            $members = Cleanup::unlinked($server);
        } catch (Throwable $e) {
            return back()->with('error', __('connectors::migration.unavailable'));
        }
        $choices = [];
        foreach ($members as $member) {
            foreach ($member['roles'] as $role) {
                $choices[Cleanup::choice($member, $role)] = [$member, $role];
            }
        }
        abort_if(array_diff($selections, array_keys($choices)), 409);
        foreach ($selections as $value) {
            [$member, $role] = $choices[$value];
            $server->cleanups()->firstOrCreate(['member' => $member['id'], 'role' => $role],
                ['name' => $member['name'], 'approved' => now()->timestamp]);
        }
        return redirect()->route('connectors.migration', $server)->with('success', __('connectors::ui.saved'));
    }

    public function cancel(Server $server, int $cleanup)
    {
        $server->cleanups()->where('automatic', false)->findOrFail($cleanup)->delete();
        return redirect()->route('connectors.migration', $server)->with('success', __('connectors::ui.saved'));
    }
}
