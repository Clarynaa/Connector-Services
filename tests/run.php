<?php

use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Support\Facades\{Cache, DB, Gate, Http, Route};
use Seat\Web\Models\Acl\{Permission, Role};
use Seat\Web\Models\User;
use SeatPlugins\ConnectorServices\Http\{PlayerController, SettingsController};
use SeatPlugins\ConnectorServices\{Link, Server, Synchronizer};
use Symfony\Component\HttpKernel\Exception\HttpException;

require __DIR__.'/bootstrap.php';

function check($value, string $label): void
{
    if (!$value) {
        throw new RuntimeException($label);
    }
    echo "PASS $label\n";
}

$metadata = json_decode(file_get_contents(__DIR__.'/../composer.json'), true, 512, JSON_THROW_ON_ERROR);
$provider = $app->getProvider(SeatPlugins\ConnectorServices\ServiceProvider::class);
check($metadata['name'] === $provider->getPackagistVendorName().'/'.$provider->getPackagistPackageName(), 'SeAT and Composer agree on the package name');
check($metadata['extra']['laravel']['providers'] === [get_class($provider)], 'Laravel package discovery declares the registered provider');
check(!isset($metadata['version']), 'Composer derives the release version from Git tags');

function form(array $data = []): Request
{
    $request = Request::create('https://seat.example/', 'POST', $data);
    $request->setLaravelSession(app('session.store'));
    $request->setUserResolver(fn () => auth()->user());
    return $request;
}

function denied(callable $call, int $status, string $test): void
{
    try {
        $call();
    } catch (HttpException $e) {
        check($e->getStatusCode() === $status, $test);
        return;
    }
    throw new RuntimeException($test);
}

$admin = User::create(['name' => 'Admin', 'admin' => 1, 'active' => 1]);
$user = User::create(['name' => 'Pilot', 'admin' => 0, 'active' => 1]);
$role = Role::create(['title' => 'Fleet']);
$user->roles()->attach($role->id);
DB::table('squads')->insert(['id' => 7, 'name' => 'Scouts']);
auth()->setUser($admin);
$settings = new SettingsController();
$players = new PlayerController();
check(Gate::allows('communications.manage'), 'SeAT admin gate');
check(in_array('can:communications.manage', Route::getRoutes()->getByName('connectors.store')->middleware()), 'settings middleware');
foreach (Server::DRIVERS as $key => $driver) {
    check(str_contains($settings->create($key)->render(), 'cs-template'), "create form $key");
}
$roleId = '123456789012345678';
$guild = '999999999999999991';
$data = [
    'name' => 'Main Discord', 'target' => $guild, 'enabled' => '1',
    'token' => 'BOT-TOKEN', 'client_id' => 'client', 'client_secret' => 'CLIENT-SECRET',
    'bindings' => [['squad' => '7', 'role' => $roleId]],
];
$settings->store(form($data), 'discord');
$settings->store(form(['name' => 'FC Discord', 'target' => '999999999999999992'] + $data), 'discord');
$server = Server::firstOrFail();
check(Server::count() === 2 && !str_contains($server->getRawOriginal('credentials'), 'BOT-TOKEN'), 'two independent servers, encrypted credentials');
check(!str_contains($settings->edit($server)->render(), 'CLIENT-SECRET'), 'secret never echoed');
check(str_contains($settings->index()->render(), 'Main Discord'), 'settings list renders');
$settings->update(form(['name' => 'Main', 'token' => '', 'client_secret' => ''] + $data), $server);
check($server->fresh()->credentials['token'] === 'BOT-TOKEN', 'blank secrets survive edits');
$settings->update(form($data), $server);
$settings->store(form(['name' => 'Another', 'token' => 'REJECTED-SECRET'] + $data), 'discord');
check(Server::count() === 2 && !session()->hasOldInput('token') && !session()->hasOldInput('client_secret'), 'duplicate target rejected without flashing secrets');
$settings->update(form(['bindings' => [['squad' => '99', 'role' => $roleId]]] + $data), $server);
check($server->fresh()->bindings[0]['squad'] === 7, 'unknown squad rejected');
session()->forget('_old_input');
event(new RouteMatched(Route::getRoutes()->getByName('seatcore::configuration.access.roles'), request()));
// Check the installed SeAT language picker, including keys that are easy
// to miss when adding a provider. Laravel fallback must not mask a gap.
$locales = require $web.'/Config/web.locale.php';
$english = require __DIR__.'/../resources/lang/en/ui.php';
function placeholders(string $message): array
{
    preg_match_all('/(?<!\w):[a-z_]+/', $message, $matches);
    sort($matches[0]);
    return $matches[0];
}
foreach (array_column($locales['languages'], 'short') as $locale) {
    $file = __DIR__."/../resources/lang/$locale/ui.php";
    check(is_file($file), "$locale available for SeAT");
    $dictionary = require $file;
    app()->setLocale($locale);
    foreach ($english as $key => $message) {
        if (empty($dictionary[$key]) || placeholders($message) !== placeholders($dictionary[$key])
            || !app('translator')->hasForLocale('connectors::ui.'.$key, $locale)) {
            throw new RuntimeException("Missing or invalid $locale translation for $key");
        }
    }
    $html = view('web::configuration.access.partials.permissions', ['role' => $role, 'role_permissions' => []])->render();
    check(str_contains($html, e($dictionary['view'].' · FC Discord'))
        && str_contains($html, e($dictionary['join'].' · Main Discord'))
        && str_contains($html, 'permissions[communications.join_1]'), "$locale role checkboxes");
    $cards = $players->index(form())->render();
    $list = $settings->index()->render();
    $edit = $settings->edit($server)->render();
    check(str_contains($cards, e($dictionary['platforms'])) && str_contains($cards, e($dictionary['join']))
        && str_contains($list, e($dictionary['settings'])) && str_contains($edit, e($dictionary['bindings']))
        && !str_contains($cards.$list.$edit, 'connectors::'), "$locale player and settings pages");
    $settings->store(form(['name' => '', 'description' => str_repeat('x', 501),
        'bindings' => [['squad' => 0, 'role' => "bad\nrole"]]] + $data), 'discord');
    $errors = session('errors')->getBag('default');
    check($errors->first('name') === str_replace(':attribute', $dictionary['name'], $dictionary['required_field'])
        && $errors->first('target') === $dictionary['duplicate_target']
        && $errors->first('bindings.0.role') === str_replace(':attribute', $dictionary['role'], $dictionary['invalid_field'])
        && $errors->first('description') === strtr($dictionary['max_length'], [':max' => '500', ':attribute' => $dictionary['description']]),
        "$locale localized form validation");
    session()->forget(['errors', '_old_input']);
}
app()->setLocale('en');
auth()->setUser($user);
check(!Gate::allows('communications.manage'), 'ordinary pilot cannot configure');
denied(fn () => $players->info(form(), $server), 404, 'hidden direct access denied');
$role->permissions()->attach(Permission::create(['title' => 'communications.view_1']));
Cache::store('redis')->flush();
$html = $players->index(form())->render();
check(str_contains($html, 'Main Discord') && !str_contains($html, 'FC Discord') && str_contains($html, 'Join restricted'), 'isolated visibility and view-only card');
denied(fn () => $players->join(form(), $server), 403, 'view alone cannot join');
$permission = Permission::create(['title' => 'communications.join_1']);
$role->permissions()->attach($permission);
Cache::store('redis')->flush();
$players->join(form(), $server);
denied(fn () => $players->callback(form(['state' => 'wrong']), $server), 403, 'invalid OAuth state');
$redirect = $players->join(form(), $server);
parse_str(parse_url($redirect->getTargetUrl(), PHP_URL_QUERY), $query);
check($query['scope'] === 'identify guilds.join', 'Discord OAuth scopes');
DB::table('squad_member')->insert(['squad_id' => 7, 'user_id' => $user->id]);
$remote = '123456789012345679';
$roles = [];
$fail = $deniedNick = false;
$nick = null;
$writes = 0;
Http::preventStrayRequests();
Http::fake(function ($request) use (&$roles, &$fail, $remote, $roleId, &$deniedNick, &$nick, &$writes) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    if ($path === '/api/oauth2/token') {
        return Http::response(['access_token' => 'temporary']);
    }
    if (str_ends_with($path, '/users/@me')) {
        return Http::response(['id' => $remote]);
    }
    if (str_ends_with($path, "/roles/$roleId")) {
        if ($fail) {
            return Http::response([], 429);
        }
        $roles = $request->method() === 'PUT' ? [$roleId] : [];
        return Http::response('', 204);
    }
    if (str_ends_with($path, "/members/$remote")) {
        if ($request->method() === 'PATCH') {
            if (!$request->hasHeader('Authorization', 'Bot BOT-TOKEN') || array_keys($request->data()) !== ['nick']) {
                return Http::response([], 400);
            }
            $writes++;
            if ($deniedNick) {
                return Http::response(['code' => 50013], 403);
            }
            $nick = $request['nick'];
        }
        return Http::response(['roles' => $roles, 'nick' => $nick]);
    }
    return Http::response([], 400);
});
$players->callback(form(['state' => $query['state'], 'code' => 'code']), $server);
$link = Link::firstOrFail();
check($roles === [$roleId] && !$link->secret && $link->synced_at, 'callback joins guild, grants squad role and discards token');
check(str_contains($players->info(form(), $server)->getContent(), $remote), 'linked account details');
$sync = new Synchronizer();
check(!$server->sync_names && !$writes, 'existing links keep their nickname until enabled');
function commandTest(array $options, int $status): string
{
    $command = new SeatPlugins\ConnectorServices\SyncCommand();
    $command->setLaravel(app());
    $tester = new Symfony\Component\Console\Tester\CommandTester($command);
    $actual = $tester->execute($options);
    if ($status !== $actual) {
        throw new RuntimeException($tester->getDisplay());
    }
    return $tester->getDisplay();
}
commandTest(['--test-name' => true], 2);
commandTest(['--link' => null], 2);
commandTest(['--server' => '0'], 2);
commandTest(['--test-name' => true, '--link' => '0'], 2);
commandTest(['--test-name' => true, '--link' => '999'], 1);
check(!$writes, 'test command requires one valid link');
$test = ['--test-name' => true, '--link' => $link->id];
check(str_contains(commandTest($test, 1), 'main character') && !$writes, 'missing main leaves name unchanged');
DB::table('users')->update(['main_character_id' => 80]);
DB::table('character_infos')->insert(['character_id' => 80, 'name' => 'Test Pilot']);
DB::table('character_affiliations')->insert(['character_id' => 80, 'corporation_id' => 9]);
check(str_contains(commandTest($test, 1), 'corporation') && !$writes, 'missing corporation leaves name unchanged');
DB::table('corporation_infos')->insert(['corporation_id' => 9, 'ticker' => 'TEST']);
$count = count(Http::recorded());
$preview = commandTest(['--preview' => true], 0);
check(str_contains($preview, 'auto=off  [TEST] Test Pilot') && count(Http::recorded()) === $count, 'preview uses main and makes no remote requests');
commandTest($test, 0);
check($nick === '[TEST] Test Pilot' && $writes === 1 && !$server->fresh()->sync_names, 'one-link test writes nickname without enabling bulk sync');
$settings->update(form(['sync_names' => '1'] + $data), $server);
check($server->fresh()->sync_names && !Server::find(2)->sync_names && $sync->run($link) && $writes === 1, 'per-guild setting and no redundant Discord writes');
DB::table('corporation_infos')->insert(['corporation_id' => 12, 'ticker' => 'NEXT']);
DB::table('character_affiliations')->update(['corporation_id' => 12]);
DB::table('squad_member')->delete();
$deniedNick = true;
check(str_contains(commandTest($test, 1), 'Manage Nicknames') && !$roles && $link->fresh()->managed === []
    && $link->fresh()->name_error === 'name_forbidden', 'Discord 403 surfaces permission guidance without blocking role revocation');
$deniedNick = false;
DB::table('squad_member')->insert(['squad_id' => 7, 'user_id' => $user->id]);
check($sync->run($link) && $nick === '[NEXT] Test Pilot' && !$link->fresh()->name_error, 'retry picks up changed affiliation');
DB::table('character_infos')->insert(['character_id' => 81, 'name' => str_repeat('Я', 28)]);
DB::table('character_affiliations')->insert(['character_id' => 81, 'corporation_id' => 9]);
DB::table('users')->where('id', $user->id)->update(['main_character_id' => 81]);
check($sync->run($link) && $nick === '[TEST] '.str_repeat('Я', 25), 'main change and Unicode-aware Discord length limit');
DB::table('squad_member')->delete();
$fail = true;
check(!$sync->run($link) && $link->fresh()->managed === [$roleId], 'failed revocation remains retryable');
$fail = false;
check($sync->run($link) && !$roles, 'squad departure removes role');
DB::table('squad_member')->insert(['squad_id' => 7, 'user_id' => $user->id]);
$sync->run($link);
$nick = 'leave unchanged';
$role->permissions()->detach($permission);
Cache::store('redis')->flush();
commandTest($test, 1);
check($nick === 'leave unchanged' && Link::count() === 1, 'one-link test refuses ineligible accounts');
check($sync->run($link) && !Link::count() && !$roles && $nick === 'leave unchanged', 'ACL revocation cleans up without renaming');

auth()->setUser($admin);
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
$group = ['UOTHER'];
$team = 'TWRONG';
$otp = null;
$title = '';
$channel = false;
$display = $card = '';
$profileWrites = $cardWrites = 0;
$data['sync_names'] = '1';
Http::fake(function ($request) use (&$group, &$team, &$otp, &$title, &$channel, &$display, &$card, &$profileWrites, &$cardWrites) {
    $action = basename(parse_url($request->url(), PHP_URL_PATH));
    switch ($action) {
        case 'openid.connect.token':
            return Http::response(['ok' => true, 'access_token' => 'sign-in']);
        case 'openid.connect.userInfo':
            return Http::response(['ok' => true, 'https://slack.com/team_id' => $team, 'https://slack.com/user_id' => 'UPILOT']);
        case 'auth.test':
            return Http::response(['ok' => true, 'team_id' => $team]);
        case 'users.profile.get':
            return Http::response(['ok' => true, 'profile' => ['display_name' => $display]]);
        case 'users.profile.set':
            $profile = json_decode($request['profile'], true);
            if ($request['user'] !== 'UPILOT' || array_keys($profile) !== ['display_name']) {
                return Http::response(['ok' => false]);
            }
            $profileWrites++;
            $display = $profile['display_name'];
            return Http::response(['ok' => true, 'profile' => $profile]);
        case 'usergroups.users.list':
            return Http::response(['ok' => true, 'users' => $group]);
        case 'usergroups.users.update':
            $group = explode(',', $request['users']);
            return Http::response(['ok' => true]);
        case 'conversations.invite':
        case 'conversations.kick':
            $channel = $action === 'conversations.invite';
            return Http::response(['ok' => true]);
        case 'send_private_msg':
            preg_match('/[0-9]{8}/', $request['message'], $matches);
            $otp = $matches[0];
            return Http::response(['retcode' => 0]);
        case 'get_group_member_list':
            return Http::response(['retcode' => 0, 'data' => [['user_id' => 12345678]]]);
        case 'get_group_member_info':
            return Http::response(['retcode' => 0, 'data' => ['user_id' => 12345678, 'role' => 'member', 'title' => $title, 'card' => $card]]);
        case 'set_group_card':
            if ($request['group_id'] !== 123456 || $request['user_id'] !== 12345678) {
                return Http::response(['retcode' => 1]);
            }
            $cardWrites++;
            $card = $request['card'];
            return Http::response(['retcode' => 0]);
        case 'set_group_special_title':
            $title = $request['special_title'];
            return Http::response(['retcode' => 0]);
    }
    return Http::response([], 400);
});
$settings->store(form(['name' => 'Slack', 'target' => 'TFLEET', 'bindings' => [
    ['squad' => '0', 'role' => 'SFLEET'], ['squad' => '0', 'role' => 'CFLEET'],
]] + $data), 'slack');
$slack = Server::whereDriver('slack')->firstOrFail();
$slackLogin = function () use ($players, $slack) {
    $url = $players->join(form(), $slack)->getTargetUrl();
    parse_str(parse_url($url, PHP_URL_QUERY), $query);
    $players->callback(form(['state' => $query['state'], 'code' => 'code']), $slack);
};
$slackLogin();
check(!Link::count(), 'wrong Slack workspace blocked');
$team = 'TFLEET';
$slackLogin();
check($channel && $group === ['UOTHER', 'UPILOT'], 'Slack channel and group assigned');
check($display === '[NEXT] Test Pilot' && $sync->run(Link::firstOrFail()) && $profileWrites === 1, 'Slack updates only the linked profile display name on join and skips duplicates');
$players->reset(form(), $slack);
check(!$channel && $group === ['UOTHER'] && !Link::count(), 'Slack reset preserves other members');
config(['connector-services.onebot' => 'https://bot.example']);
$settings->store(form(['name' => 'QQ', 'target' => '123456', 'bindings' => [
    ['squad' => '0', 'role' => 'title:FC'],
]] + $data), 'qq');
$qq = Server::whereDriver('qq')->firstOrFail();
$players->join(form(['qq' => '12345678']), $qq);
$players->verify(form(['otp' => '00000000']), $qq);
check(!Link::count(), 'invalid QQ code blocked');
denied(fn () => $players->verify(form(['otp' => $otp]), $qq), 403, 'QQ challenge cannot be replayed');
$players->join(form(['qq' => '12345678']), $qq);
$players->verify(form(['otp' => $otp]), $qq);
check($title === 'FC', 'QQ verified account gets title');
check($card === '[NEXT] Test Pilot' && $sync->run(Link::firstOrFail()) && $cardWrites === 1, 'QQ updates group card independently of title and skips duplicates');
$qq->update(['enabled' => false]);
$settings->destroy($qq);
check($qq->fresh(), 'deletion blocked with live accounts');
check($sync->run(Link::firstOrFail()) && $title === '' && !Link::count(), 'disabled QQ server revokes title');
$settings->destroy($qq);
check(!$qq->fresh(), 'empty disabled server can be deleted');

require __DIR__.'/roles.php';
require __DIR__.'/discord-names.php';
require __DIR__.'/revocation.php';
require __DIR__.'/mumble-transport.php';
require __DIR__.'/migration.php';

$schedule = app(Illuminate\Console\Scheduling\Schedule::class);
check(collect($schedule->events())->contains(fn ($event) => str_contains($event->command, 'connector-services:sync')
    && $event->expression === '*/5 * * * *'), 'recurring sync registered');
$savedLinks = Link::count();
$automaticMigration->down();
$controlsMigration->down();
check($savedLinks > 0 && Link::count() === $savedLinks && $voice->fresh()->squadRoles()->count() === 1,
    'migration rollback preserves accounts and platform mappings');
$controlsMigration->up();
check($voice->fresh()->mode() === 'normal' && $voice->fresh()->grace() === 0 && Link::count() === $savedLinks,
    'upgrading existing records retains links and defaults to immediate enforcement');
$controlsMigration->down();
// Older migrations predate the controls and require an empty database to uninstall.
Link::query()->delete();
$roleMigration->down();
$nameMigration->down();
$migration->down();
check(!Illuminate\Support\Facades\Schema::hasTable('connector_servers'), 'rollback');
