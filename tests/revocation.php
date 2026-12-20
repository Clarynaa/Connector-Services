<?php

// Exercise the normal scheduled command with an ordinary pilot and no live HTTP.
use Illuminate\Support\Facades\{Cache, DB, Http};
use Seat\Web\Models\Acl\{Permission, Role};
use Seat\Web\Models\User;
use SeatPlugins\ConnectorServices\Server;

$pilot = User::create(['name' => 'Revocation test', 'admin' => false, 'active' => true]);
$access = Role::create(['title' => 'Connector test']);
$pilot->roles()->attach($access->id);
$guild = '111111111111111111';
$remote = '222222222222222222';
$baseline = '333333333333333333';
$fleet = '444444444444444444';
$unrelated = '555555555555555555';
$destination = Server::create([
    'driver' => 'discord', 'name' => 'Access test', 'target' => $guild,
    'enabled' => true, 'credentials' => ['token' => 'test'],
    'bindings' => [['squad' => 0, 'role' => $baseline], ['squad' => 72, 'role' => $fleet]],
]);
foreach (['view', 'join'] as $action) {
    $grants[$action] = Permission::create(['title' => "communications.{$action}_{$destination->id}"]);
    $access->permissions()->attach($grants[$action]);
}
DB::table('squads')->insert(['id' => 72, 'name' => 'Fleet']);
DB::table('squad_member')->insert(['user_id' => $pilot->id, 'squad_id' => 72]);
$held = [$unrelated];
$unexpected = [];
$blocked = false;
$member = "https://discord.com/api/v10/guilds/$guild/members/$remote";
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(function ($request) use (&$held, &$unexpected, &$blocked, $baseline, $fleet, $member) {
    if ($request->method() === 'GET' && $request->url() === $member) {
        return Http::response(['roles' => $held]);
    }
    foreach ([$baseline, $fleet] as $id) {
        if ($request->url() !== "$member/roles/$id") {
            continue;
        }
        if ($request->method() === 'PUT') {
            $held[] = $id;
            return Http::response('', 204);
        }
        if ($request->method() === 'DELETE') {
            if ($blocked && $id === $baseline) {
                return Http::response(['code' => 50013], 403);
            }
            $held = array_values(array_diff($held, [$id]));
            return Http::response('', 204);
        }
    }
    $unexpected[] = $request->method().' '.$request->url();
    return Http::response([], 400);
});

$options = ['--server' => $destination->id];
$savedBindings = $destination->bindings;
$destination->update(['bindings' => [$savedBindings[0]]]);
$record = $destination->links()->create(['user_id' => $pilot->id, 'remote_id' => $remote, 'managed' => []]);
commandTest($options, 0);
$destination->update(['bindings' => [$savedBindings[1]]]);
$blocked = true;
commandTest($options, 1);
check($record->fresh()->failed && $held === [$unrelated, $baseline],
    'a failed Discord removal withholds replacement access');
$blocked = false;
commandTest($options, 0);
check(!$record->fresh()->failed && $held === [$unrelated, $fleet],
    'a successful retry removes the old Discord role before granting its replacement');
$destination->update(['bindings' => $savedBindings]);
$record->update(['removing' => true]);
commandTest($options, 0);

foreach (['join', 'view', 'role', 'inactive', 'deleted'] as $reason) {
    $record = $destination->links()->create(['user_id' => $pilot->id, 'remote_id' => $remote, 'managed' => []]);
    commandTest($options, 0);
    check($held === [$unrelated, $baseline, $fleet], "Discord grants before loss of access ($reason)");
    match ($reason) {
        'join', 'view' => $access->permissions()->detach($grants[$reason]),
        'role' => $pilot->roles()->detach($access),
        'inactive' => $pilot->update(['active' => false]),
        'deleted' => DB::table('users')->where('id', $pilot->id)->delete(),
    };
    Cache::store('redis')->flush(); // In-memory test store, simulate expiry of the SeAT ACL cache.
    if ($reason === 'join') {
        $blocked = true;
        commandTest($options, 1);
        check($record->fresh()->failed && $record->fresh()->removing && $held === [$unrelated, $baseline],
            'a forbidden role stays pending while the next Discord role is revoked');
        $blocked = false;
    }
    commandTest($options, 0);
    check($held === [$unrelated] && !$record->fresh(), "managed Discord roles revoked after $reason");
    if (isset($grants[$reason])) {
        $access->permissions()->attach($grants[$reason]);
    } elseif ($reason === 'role') {
        $pilot->roles()->attach($access);
    } elseif ($reason === 'inactive') {
        $pilot->update(['active' => true]);
    }
    Cache::store('redis')->flush();
}
check(!$unexpected, 'Discord cleanup never kicks, bans or deletes the member or guild roles');
