<?php

use Illuminate\Support\Facades\{DB, Http};
use SeatPlugins\ConnectorServices\Server;

$fc = Server::findOrFail(2);
DB::table('squads')->insert(['id' => 8, 'name' => 'Strike Wing']);
$fcData = ['name' => 'FC Discord', 'client_id' => 'client', 'enabled' => '1', 'sync_names' => '0'];
$original = $fc->bindings;
$existing = '125001000000000001';
$created = '125001000000000006';
$autoId = '125001000000000007';
$rolesById = [
    $fc->target => ['name' => '@everyone'],
    $existing => ['name' => 'Fleet Command', 'permissions' => '8'],
    '125001000000000002' => ['name' => 'Ops'],
    '125001000000000003' => ['name' => 'OPS'],
    '125001000000000004' => ['name' => 'Integration', 'managed' => true],
    '125001000000000005' => ['name' => 'Логистика'],
];
$failList = $failWrite = false;
$writes = $lookups = 0;
$memberships = ['125001000000000008'];
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(function ($r) use ($fc, $created, $autoId, &$lookups, &$writes, &$rolesById, &$failList, &$failWrite, &$memberships) {
    $url = "https://discord.com/api/v10/guilds/{$fc->target}";
    if (!$r->hasHeader('Authorization', 'Bot BOT-TOKEN')) {
        return Http::response([], 403);
    }
    if ($r->url() === "$url/roles" && $r->method() === 'GET') {
        $lookups++;
        if ($failList) {
            return Http::response([], 429);
        }
        $roles = [];
        foreach ($rolesById as $id => $props) {
            $roles[] = ['id' => (string) $id] + $props;
        }
        return Http::response($roles);
    }
    if ($r->url() === "$url/roles" && $r->method() === 'POST') {
        if ($failWrite || $r['permissions'] !== '0' || $r['mentionable'] !== false) {
            return Http::response([], 403);
        }
        $id = $r['name'] === 'Strike Wing' ? $autoId : $created;
        $writes++;
        $rolesById[$id] = ['name' => $r['name']];
        return Http::response(['id' => $id, 'name' => $r['name']]);
    }
    $member = "$url/members/123456789012345679";
    if ($r->url() === $member && $r->method() === 'GET') {
        return Http::response(['roles' => $memberships]);
    }
    if (str_starts_with($r->url(), "$member/roles/")) {
        $role = basename($r->url());
        if ($r->method() === 'PUT') {
            $memberships[] = $role;
        } else {
            $memberships = array_values(array_diff($memberships, [$role]));
        }
        return Http::response('', 204);
    }
    return Http::response([], 400);
});
$save = function (array $rows, array $options = []) use ($settings, $fc, $fcData) {
    session()->forget(['errors', '_old_input']);
    $settings->update(form($options + ['bindings' => $rows] + $fcData), $fc);
    return session('errors')?->first();
};
$named = ['squad' => '9', 'role' => 'Fleet Command'];
$create = ['squad' => '8', 'role' => 'Wing Leads', 'create' => '1'];
foreach ([
    ['Missing', 'No Discord role'],
    ['ops', 'multiple roles'],
    ['@everyone', 'reserved'],
    ['@here', 'reserved'],
    ['Integration', 'reserved'],
    [$fc->target, 'reserved'],
] as [$name, $hint]) {
    $error = $save([$create, ['role' => $name] + $named]);
    check(str_contains((string) $error, $hint) && !$writes && $fc->fresh()->bindings === $original,
        "invalid Discord name $name prevents partial creation and settings changes");
}
check($save([['squad' => '0'] + $create]) && $save([$create], ['enabled' => '0'])
    && $save([['auto' => '1'] + $create]) && $save([['role' => $existing] + $create]) && !$writes,
    'named creation requires an enabled server, specific squad, name and single mode');
$failList = true;
check($save([$create], ['client_secret' => 'DO-NOT-FLASH']) && !$writes
    && !session()->hasOldInput('client_secret') && $fc->fresh()->bindings === $original,
    'failed Discord lookup preserves settings without flashing credentials');
$failList = false;
$failWrite = true;
check($save([$create]) && !$writes && $fc->fresh()->bindings === $original,
    'Discord create denial leaves saved settings intact');
$failWrite = false;
$previous = $lookups;
$rows = [
    ['create' => '1', 'role' => 'fleet command'] + $named,
    ['role' => 'ЛОГИСТИКА'] + $named,
    $create,
    ['squad' => '9', 'role' => 'wing leads', 'create' => '1'],
    ['squad' => '8', 'auto' => '1'],
    ['squad' => '9', 'role' => '125001000000000002'],
];
check(!$save($rows) && $writes === 1 && $lookups === $previous + 1, 'one guild lookup and one write for mixed named bindings');
$saved = $fc->fresh()->bindings;
check($saved[0]['role'] === $existing && $saved[1]['role'] === '125001000000000005'
    && $saved[2]['role'] === $created && $saved[3]['role'] === $created && $saved[4]['auto']
    && $saved[5]['role'] === '125001000000000002' && !$fc->squadRoles()->exists(),
    'Discord pins exact IDs for unique Unicode names and keeps explicit IDs and automatic bindings');
check(!$save($rows) && $writes === 1, 'resubmitting the same named request reuses the created role');
$rolesById[$existing]['name'] = 'Renamed externally';
$rolesById['125001000000000009'] = ['name' => 'Fleet Command'];
$previous = $lookups;
$idRows = array_map(fn ($row) => array_diff_key($row, ['label' => 1]), $saved);
check(!$save($idRows) && $lookups === $previous && $saved === $fc->fresh()->bindings,
    'ordinary settings edits retain pinned IDs after external rename and name reuse');
$edit = $settings->edit($fc->fresh())->render();
check(str_contains($edit, 'fleet command') && str_contains($edit, $existing), 'pinned Discord ID and lookup label shown');
DB::table('squad_member')->insert([['squad_id' => 8, 'user_id' => $admin->id], ['squad_id' => 9, 'user_id' => $admin->id]]);
$fcLink = $fc->links()->create(['user_id' => $admin->id, 'remote_id' => '123456789012345679', 'managed' => []]);
commandTest(['--server' => $fc->id], 0);
check($writes === 2 && $fc->squadRoles()->count() === 1 && $fc->squadRoles()->first()->role === $autoId
    && $rolesById[$existing] === ['name' => 'Renamed externally', 'permissions' => '8']
    && !in_array('125001000000000009', $memberships, true) && in_array($existing, $memberships, true)
    && in_array($autoId, $memberships, true) && count(array_keys($memberships, $created, true)) === 1,
    'sync combines pinned and auto roles without renaming, editing permissions or retargeting a reused name');
DB::table('squad_member')->where('squad_id', 9)->delete();
commandTest(['--server' => $fc->id], 0);
check(!in_array($existing, $memberships, true) && in_array($created, $memberships, true),
    'leaving one squad preserves shared grants still needed by another');
check($sync->run($fcLink, true) && $memberships === ['125001000000000008'] && isset($rolesById[$existing], $rolesById[$created]),
    'unlink removes managed memberships and keeps external roles and unrelated memberships');
