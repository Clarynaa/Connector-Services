<?php

// Additional integration cases for tests/run.php. No real provider credentials.
use Illuminate\Support\Facades\{DB, Http};
use SeatPlugins\ConnectorServices\{Link, RoleProvisioner, Server, SquadRole};

DB::table('squads')->insert(['id' => 9, 'name' => 'Unbound']);
$auto = ['squad' => '7', 'auto' => '1'];
$base = ['client_id' => 'client', 'sync_names' => '0', 'enabled' => '1', 'name' => 'Main Discord'];
$server->refresh();
foreach ([['squad' => '0'], ['squad' => '77'], ['role' => $roleId]] as $bad) {
    $settings->update(form(['bindings' => [$bad + $auto]] + $base), $server);
    check(session()->has('errors') && $server->fresh()->bindings === [['squad' => 7, 'role' => $roleId]],
        'invalid automatic binding rejected '.json_encode($bad));
    session()->forget(['errors', '_old_input']);
}
$settings->store(form(['name' => 'QQ', 'target' => '123456', 'bindings' => [$auto]] + $data), 'qq');
check(!Server::whereDriver('qq')->exists() && !str_contains($settings->create('qq')->render(), 'name="bindings[0][auto]"'), 'QQ has no auto-admin path');
session()->forget(['errors', '_old_input']);

$settings->update(form(['bindings' => [$auto, $auto]] + $base), $server);
check($server->fresh()->bindings === [['squad' => 7, 'auto' => true]], 'automatic binding is opt-in and deduplicated');
$rendered = $settings->edit($server)->render();
check(str_contains($rendered, 'name="bindings[0][auto]" value="1" checked') && str_contains($rendered, 'Pending'), 'settings show pending creation');

Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
$createdId = '222222222222222222';
$taken = '333333333333333333';
$inventory = [$guild => '@everyone', $taken => 'Scouts'];
$assigned = [];
$rolePosts = $rolePatches = 0;
$denyCreate = false;
Http::fake(function ($r) use (&$inventory, &$assigned, &$rolePosts, &$rolePatches, &$denyCreate, &$createdId, $guild, $remote) {
    $path = parse_url($r->url(), PHP_URL_PATH);
    $prefix = "/api/v10/guilds/$guild";
    if (!$r->hasHeader('Authorization', 'Bot BOT-TOKEN')) {
        return Http::response([], 403);
    }
    if ($path === "$prefix/roles" && $r->method() === 'GET') {
        $list = [];
        foreach ($inventory as $id => $n) {
            $list[] = ['id' => (string) $id, 'name' => $n];
        }
        return Http::response($list);
    }
    if ($path === "$prefix/roles" && $r->method() === 'POST') {
        if ($denyCreate || $r['permissions'] !== '0' || $r['mentionable'] !== false) {
            return Http::response([], 403);
        }
        $rolePosts++;
        $inventory[$createdId] = $r['name'];
        return Http::response(['id' => $createdId, 'name' => $r['name']]);
    }
    if ($path === "$prefix/roles/$createdId" && $r->method() === 'PATCH' && array_keys($r->data()) === ['name']) {
        $rolePatches++;
        $inventory[$createdId] = $r['name'];
        return Http::response(['id' => $createdId, 'name' => $r['name']]);
    }
    if ($path === "$prefix/members/$remote") {
        return Http::response(['roles' => $assigned]);
    }
    if (str_starts_with($path, "$prefix/members/$remote/roles/")) {
        $role = basename($path);
        if ($r->method() === 'PUT') {
            $assigned[] = $role;
        } else {
            $assigned = array_values(array_diff($assigned, [$role]));
        }
        return Http::response('', 204);
    }
    return Http::response([], 400);
});
$filter = ['--server' => $server->id];
$plan = commandTest(['--preview' => true] + $filter, 0);
check(str_contains($plan, 'squad=7 role=Scouts') && !str_contains($plan, 'Unbound')
    && !Http::recorded()->count() && !SquadRole::count(), 'preview includes only bound squads and performs no writes');
commandTest($filter, 1);
$map = $server->squadRoles()->firstOrFail();
check($map->failed && !$map->role && $rolePosts === 0, 'a name collision cannot adopt an unrelated Discord role');
unset($inventory[$taken]);
$denyCreate = true;
commandTest($filter, 1);
check(!$map->fresh()->role, 'role creation denial stays pending');
$denyCreate = false;
commandTest($filter, 0);
commandTest($filter, 0);
check($rolePosts === 1 && !$map->fresh()->failed && $map->fresh()->role === $createdId && !Link::count()
    && str_contains($settings->edit($server)->render(), $createdId), 'one unprivileged role created and shown even with no links');
check(!Server::find(2)->squadRoles()->exists(), 'same squad on other guild remains untouched');

$discordLink = $server->links()->create(['user_id' => $admin->id, 'remote_id' => $remote, 'managed' => []]);
DB::table('squad_member')->insert(['user_id' => $admin->id, 'squad_id' => 7]);
$server->update(['bindings' => [['squad' => 7, 'auto' => true], ['squad' => 9, 'auto' => true]]]);
$requests = Http::recorded()->count();
$one = ['--link' => $discordLink->id];
$plan = commandTest(['--preview' => true] + $one, 0);
check(Http::recorded()->count() === $requests && str_contains($plan, 'role=Scouts') && !str_contains($plan, 'Unbound'),
    'link preview includes only the linked pilot’s squads and makes no provider calls');
commandTest($one, 0);
check($assigned === [$createdId] && $rolePosts === 1 && $server->squadRoles()->count() === 1,
    'one-link sync skips other bound squads');
$server->update(['bindings' => [['squad' => 7, 'auto' => true]]]);
check($sync->run($discordLink) && $assigned === [$createdId], 'linked member receives generated role');
DB::table('squads')->where('id', 7)->update(['name' => 'Recon']);
commandTest($filter, 0);
check($rolePatches === 1 && $inventory[$createdId] === 'Recon' && $assigned === [$createdId], 'squad rename updates only the created Discord role name');
unset($inventory[$createdId]);
$createdId = '444444444444444444';
commandTest($filter, 0);
check($assigned === [$createdId] && $rolePosts === 2, 'deleted Discord role repaired and membership moved');
DB::table('squad_member')->where('user_id', $admin->id)->delete();
commandTest($filter, 0);
check(!$assigned, 'squad departure removes managed Discord grant');
DB::table('squad_member')->insert(['user_id' => $admin->id, 'squad_id' => 7]);
commandTest($filter, 0);
$settings->update(form($base), $server);
commandTest($filter, 0);
check(!$assigned && isset($inventory[$createdId]), 'unbinding removes grant and preserves role');
$settings->update(form(['bindings' => [$auto]] + $base), $server);
commandTest($filter, 0);
check($rolePosts === 2 && $assigned === [$createdId], 'rebinding reuses stored ID');
$server->update(['enabled' => false]);
commandTest($filter, 0);
check(!$assigned && !$discordLink->fresh(), 'disabled server revokes access without creating new roles');
$requests = Http::recorded()->count();
commandTest(['--server' => '999999'], 1);
check(Http::recorded()->count() === $requests, 'unknown connector ID cannot trigger other syncs');

Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
$team = 'TWRONG';
$groupName = null;
$groupMembers = [];
$paused = false;
$groupCreations = 0;
Http::fake(function ($r) use (&$team, &$groupName, &$paused, &$groupMembers, &$groupCreations) {
    $action = basename(parse_url($r->url(), PHP_URL_PATH));
    $ok = ['ok' => true];
    $group = ['id' => 'SRECON', 'name' => $groupName, 'date_delete' => $paused ? 1 : 0];
    switch ($action) {
        case 'auth.test':
            return Http::response($ok + ['team_id' => $team]);
        case 'usergroups.list':
            return Http::response($ok + ['usergroups' => $groupName === null ? [] : [$group]]);
        case 'usergroups.create':
            $groupCreations++;
            $groupName = $r['name'];
            return Http::response($ok + ['usergroup' => ['id' => 'SRECON', 'name' => $groupName]]);
        case 'usergroups.update':
            if ($r['usergroup'] !== 'SRECON') {
                return Http::response(['ok' => false]);
            }
            $groupName = $r['name'];
            return Http::response($ok + ['usergroup' => ['id' => 'SRECON', 'name' => $groupName]]);
        case 'usergroups.users.list':
            return Http::response($paused ? ['ok' => false] : $ok + ['users' => $groupMembers]);
        case 'usergroups.users.update':
            if ($paused || empty($r['users'])) {
                return Http::response(['ok' => false]);
            }
            $groupMembers = explode(',', $r['users']);
            return Http::response($ok);
        case 'usergroups.enable':
        case 'usergroups.disable':
            $paused = $action === 'usergroups.disable';
            return Http::response($ok);
    }
    return Http::response([], 400);
});
$slack->update(['sync_names' => false, 'bindings' => [['squad' => 7, 'auto' => true]]]);
$filter = ['--server' => $slack->id];
commandTest($filter, 1);
check(!$groupCreations, 'Slack refuses creation on a different workspace');
$team = $slack->target;
$link = $slack->links()->create(['user_id' => $admin->id, 'remote_id' => 'UPILOT', 'managed' => []]);
commandTest($filter, 0);
check($groupCreations === 1 && $groupName === 'Recon' && $groupMembers === ['UPILOT'], 'Slack creates and populates a user group');
DB::table('squads')->where('id', 7)->update(['name' => 'Explorers']);
commandTest($filter, 0);
check($groupName === 'Explorers' && $groupCreations === 1 && $groupMembers === ['UPILOT'],
    'Slack renames the managed group in place without replacing membership');
DB::table('squads')->where('id', 7)->update(['name' => 'Recon']);
check($sync->run($link, true) && $paused, 'Slack disables an owned group when the last pilot leaves');
$link = $slack->links()->create(['user_id' => $admin->id, 'remote_id' => 'UNEXT', 'managed' => []]);
check($sync->run($link) && !$paused && $groupMembers === ['UNEXT'] && $groupCreations === 1, 'Slack reactivation replaces stale last member');
$groupMembers[] = 'UOTHER';
check($sync->run($link, true) && $groupMembers === ['UOTHER'] && !$paused, 'Slack leaves other group members intact');

$voice = Server::create(['driver' => 'mumble', 'name' => 'Voice', 'enabled' => true, 'target' => '1',
    'credentials' => ['address' => 'example.test', 'token' => 'ice-test'], 'bindings' => [['squad' => 7, 'auto' => true]]]);
check(RoleProvisioner::targets($voice) === [7 => 'seat_7_recon'], 'Mumble automatically uses a namespaced group key');
$voice->squadRoles()->create(['squad_id' => 7, 'role' => 'seat_7_recon']);
DB::table('squads')->where('id', 7)->update(['name' => 'Changed']);
check(RoleProvisioner::targets($voice) === [7 => 'seat_7_recon'], 'Mumble preserves channel ACL references across squad renames');
DB::table('squads')->where('id', 7)->delete();
check(!$voice->rolesFor($admin) && !RoleProvisioner::targets($voice), 'deleted squad never grants from stale membership rows');
