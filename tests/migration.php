<?php

use Illuminate\Support\Facades\{Artisan, Cache, DB, Http, Route};
use Illuminate\Support\Carbon;
use SeatPlugins\ConnectorServices\{AccessPlan, Cleanup, ForceSync, Link, Notices, Server};
use SeatPlugins\ConnectorServices\Http\MigrationController;

auth()->setUser($admin);
$screen = new MigrationController();
foreach (['migration', 'roster', 'force', 'approve', 'cancel'] as $action) {
    $route = Route::getRoutes()->getByName('connectors.'.$action);
    check(in_array('can:communications.manage', $route->middleware())
        && ($action === 'migration' || !in_array('GET', $route->methods())), "admin-only $action");
}
Carbon::setTestNow(Carbon::parse('2027-01-01 00:00:00 UTC'));
$binding = '333333333333333330';
$second = '333333333333333331';
$third = '333333333333333332';
$target = '111111111111111110';
$person = '222222222222222220';
$visitor = '222222222222222221';
$machine = '222222222222222222';
$owner = '222222222222222223';
DB::table('squads')->insert(['id'=>88,'name'=>'Fleet']);
$attrs = ['name'=>'Migration', 'enabled'=>'1','target'=>$target,'token'=>'fake','client_id'=>'test','client_secret'=>'fake',
    'mode'=>'grant','minutes'=>'60','until'=>'2027-01-02T00:00','notify'=>'1','unlinked'=>'1',
    'bindings'=>[['squad'=>0,'role'=>$binding],['squad'=>88,'role'=>$second]]];
$settings->store(form($attrs), 'discord');
$migrating = Server::whereTarget($target)->firstOrFail();
check($migrating->mode()==='grant' && $migrating->grace()===3600 && $migrating->policy['notify'], 'server migration policy saved');
check((bool) array_filter(Notices::forUser($admin), fn ($x)=>str_contains($x,'Migration')), 'eligible pilot sees migration reminder');
$settings->update(form(['until'=>'2026-01-01T02:00']+$attrs),$migrating);
check(session()->has('errors') && $migrating->fresh()->policy === $migrating->policy, 'past protection deadline rejected');
session()->forget(['errors','_old_input']);
$linked = $migrating->links()->create(['user_id'=>$admin->id,'remote_id'=>$person,'managed'=>[$second]]);
$filter=['--server'=>(string)$migrating->id];
$members=[$person=>[$second,$third], $visitor=>[$second,$third], $machine=>[$second], $owner=>[$second]];
$requests=[];
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(function($request) use (&$requests,&$members,$target,$machine,$owner,$binding,$second) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    $requests[]=$request->method().' '.$path;
    $root="/api/v10/guilds/$target";
    if ($path===$root) return Http::response(['owner_id'=>$owner]);
    if ($path==="$root/roles") return Http::response([['id'=>$second,'name'=>'FC'],['id'=>$binding,'name'=>'Base']]);
    if ($path==="$root/members") {
        $page=[];
        foreach ($members as $id=>$roles) {
            $page[]=['user'=>['id'=>(string)$id,'username'=>'pilot'.$id,'bot'=>(string)$id===$machine],'roles'=>$roles];
        }
        return Http::response($page);
    }
    if (preg_match("~^$root/members/([0-9]+)(?:/roles/([0-9]+))?$~",$path,$parts)) {
        $id=$parts[1];
        if ($request->method()==='GET') return Http::response(['roles'=>$members[$id]]);
        if (isset($parts[2])) {
            if ($request->method()==='DELETE') $members[$id]=array_values(array_diff($members[$id],[$parts[2]]));
            elseif ($request->method()==='PUT') $members[$id][]=$parts[2];
            else return Http::response([],400);
            return Http::response('',204);
        }
    }
    return Http::response([],400);
});
commandTest($filter,0);
check($members[$person]===[$second,$third,$binding] && !array_filter($requests,fn($r)=>str_starts_with($r,'DELETE')), 'grant only adds access without removing old grants');
check(!$sync->run($linked,true) && !$linked->fresh()->removing,'grant only blocks destructive reset');
$members[$person]=[$third,$binding];
commandTest($filter,0);
check(!in_array($second,$members[$person]), 'held privileges are never re-granted');
$members[$person][]=$second;
$previous=count($requests);
$policy=$migrating->policy;
$migrating->update(['policy'=>['mode'=>'preview']+$policy]);
commandTest($filter,0);
commandTest($filter+['--test-name'=>true,'--link'=>(string)$linked->id],1);
$screen->force($migrating);
check(!$sync->run($linked) && count($requests)===$previous,'preview blocks live sync, force and name writes');
denied(fn()=>$players->reset(form(),$migrating),403,'preview denies player reset');
denied(fn()=>$players->join(form(),$migrating),403,'preview denies joining and OAuth requests');
$settings->update(form(['mode'=>'preview','bindings'=>[['squad'=>88,'role'=>'New','create'=>1]]]+$attrs),$migrating);
check(session()->has('errors') && count($requests)===$previous,'preview blocks creation on save');
session()->forget(['errors','_old_input']);
foreach (array_column($locales['languages'],'short') as $locale) {
    app()->setLocale($locale);
    $dict = require __DIR__."/../resources/lang/$locale/migration.php";
    foreach (require __DIR__.'/../resources/lang/en/migration.php' as $key=>$label) {
        if (empty($dict[$key]) || placeholders($label)!==placeholders($dict[$key])) throw new Exception($locale.' '.$key);
    }
    $html = $screen->show(form(),$migrating)->getContent();
    check(str_contains($html,e($dict['dashboard'])) && !str_contains($html,'connectors::')
        && str_contains($html,$second) && str_contains($html,$visitor) && !str_contains($html,$machine) && !str_contains($html,$owner),
        "$locale dashboard shows only relevant unlinked humans and managed roles");
}
app()->setLocale('en');
$member=Cleanup::unlinked($migrating)[$visitor];
$selection = ['selections'=>[Cleanup::choice($member,$second)], 'confirm'=>'1'];
denied(fn()=>$screen->approve(form($selection),$migrating),403,'preview forbids unlinked approval');
$migrating->update(['policy'=>$policy]);
denied(fn()=>$screen->approve(form(['selections'=>[Cleanup::choice($member,$third)],'confirm'=>1]),$migrating),409,'unbound roles cannot be selected');
$screen->approve(form($selection),$migrating);
commandTest($filter,0);
check($migrating->cleanups()->count()===1 && in_array($second,$members[$visitor]), 'unlinked removal held until deadline and grace');
Carbon::setTestNow(now()->addDay());
check($migrating->mode()==='normal','deadline ends grant-only mode');
$previous=count($requests);
$preview=commandTest($filter+['--preview'=>true],0);
check(count($requests)===$previous && str_contains($preview,$second) && !$linked->fresh()->losses, 'preview reports role ID without starting timer or HTTP traffic');
commandTest($filter,0);
check(in_array($second,$members[$person]) && $linked->fresh()->losses && Notices::forUser($admin), 'grace begins and notice appears');
DB::table('squad_member')->insert(['user_id'=>$admin->id,'squad_id'=>88]);
Carbon::setTestNow(now()->addMinutes(20));
commandTest($filter,0);
check(!$linked->fresh()->losses && in_array($second,$members[$person]),'restored entitlement cancels pending removal');
DB::table('squad_member')->where('squad_id',88)->delete();
commandTest($filter,0);
Carbon::setTestNow(now()->addMinutes(40));
commandTest($filter,0);
check(in_array($second,$members[$person]) && $members[$visitor]===[$third] && !$migrating->cleanups()->exists(),'only approved unlinked role revoked at deadline, independent linked grace intact');
Carbon::setTestNow(now()->addMinutes(20));
commandTest($filter,0);
check(!in_array($second,$members[$person]) && !$linked->fresh()->losses && in_array($third,$members[$person]),'expired role revoked, unrelated role retained');
$migrating->update(['enabled'=>false]);
commandTest($filter,0);
check($linked->fresh()->losses && !$linked->fresh()->removing && in_array($binding,$members[$person]),'full access loss waits without committing to unlink');
$migrating->update(['enabled'=>true]);
commandTest($filter,0);
check(!$linked->fresh()->losses && !$linked->fresh()->removing,'restored server access cancels unlink');
$members[$visitor][]=$second;
$screen->approve(form($selection),$migrating);
$joined=$migrating->links()->create(['user_id'=>$user->id,'remote_id'=>$visitor,'managed'=>[]]);
Carbon::setTestNow(now()->addHours(2));
check(Cleanup::process($migrating) && !$migrating->cleanups()->exists() && in_array($second,$members[$visitor]),'linking before cleanup cancels the unlinked removal');
$joined->delete();
$migrating->update(['enabled'=>false]);
commandTest($filter,0);
Carbon::setTestNow(now()->addHour());
commandTest($filter,0);
check(!$linked->fresh() && $members[$person]===[$third], 'expired access grace unlinks and removes only managed roles');
check(!array_filter($requests,fn($r)=>preg_match('~^DELETE .*/members/[0-9]+$~',$r)), 'no Discord member kicks');

$kernel = new class {
    public array $calls = [];
    public function call($name, $args) {
        $this->calls[] = [$name, $args];
        commandTest($args, 0);
        return 0;
    }
};
Artisan::swap($kernel);
$bus = new Illuminate\Support\Testing\Fakes\BusFake(new Illuminate\Bus\Dispatcher(app()));
app()->instance(Illuminate\Contracts\Bus\Dispatcher::class, $bus);
$screen->force($migrating);
$screen->force($migrating);
$jobs = $bus->dispatched(ForceSync::class);
check($jobs->count() === 1 && $jobs->first()->queue === 'high', 'repeated clicks queue one job on the SeAT high queue');
$queued = $jobs->first();
$queued->handle();
check($kernel->calls === [['connector-services:sync', $filter]]
    && Cache::get('connectors:force:'.$migrating->id)[0] === 'complete', 'Force Sync runs exactly one selected server');
$migrating->update(['policy'=>['mode'=>'preview']+$policy]);
$queued->handle();
check(count($kernel->calls) === 1 && Cache::get('connectors:force:'.$migrating->id)[0] === 'skipped',
    'queued command skips after change to preview');
Carbon::setTestNow();

require __DIR__.'/automatic.php';
require __DIR__.'/all-discord-roles.php';

// Verify provider-specific membership discovery and protected grants.
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
$changes = [];
$qqServer = Server::create(['driver'=>'qq','name'=>'QQ migration','target'=>'34567890','enabled'=>true,
    'credentials'=>['token'=>'test'],'bindings'=>[['squad'=>88,'role'=>'admin'],['squad'=>88,'role'=>'title:FC']],
    'policy'=>['mode'=>'grant']]);
$slack->update(['enabled'=>true, 'policy'=>['mode'=>'grant'], 'bindings'=>[['squad'=>88,'role'=>'SRECON'],['squad'=>88,'role'=>'CTEST00']]]);
$teamId=$slack->target;
Http::fake(function ($request) use (&$changes,$teamId) {
    $method=basename(parse_url($request->url(),PHP_URL_PATH));
    $ok = ['ok'=>true];
    $onebot = ['retcode'=>0];
    $qqMember = ['user_id'=>12345678,'role'=>'admin','title'=>'FC','nickname'=>'Pilot'];
    switch ($method) {
        case 'users.list':
            return Http::response($ok + ['members'=>[['id'=>'UPILOT'],['id'=>'UBOT','is_bot'=>true],['id'=>'UOWNER','is_owner'=>true]]]);
        case 'auth.test': return Http::response($ok + ['team_id'=>$teamId]);
        case 'usergroups.users.list': return Http::response($ok + ['users'=>['UPILOT','UOTHER']]);
        case 'conversations.members': return Http::response($ok + ['members'=>['UPILOT']]);
        case 'usergroups.users.update':
        case 'conversations.kick':
            $changes[]=$method;
            return Http::response($ok);
        case 'get_group_member_list': return Http::response($onebot + ['data'=>[$qqMember,['user_id'=>12345679,'role'=>'owner']]]);
        case 'get_group_member_info': return Http::response($onebot + ['data'=>$qqMember]);
        case 'set_group_admin':
        case 'set_group_special_title':
            $changes[]=$method;
            return Http::response($onebot);
    }
    return Http::response([],400);
});
$qqRoster = Cleanup::unlinked($qqServer);
$slackRoster = Cleanup::unlinked($slack);
check(count($qqRoster)===1 && $qqRoster[12345678]['roles']===['admin','title:FC'], 'QQ roster excludes owner and identifies mapped title and admin');
check(count($slackRoster)===1 && $slackRoster['UPILOT']['roles']===['SRECON','CTEST00'], 'Slack roster excludes bots and owners and matches groups and channels');
foreach ([[$qqServer,'12345678',['admin','title:FC']],[$slack,'UPILOT',['SRECON','CTEST00']]] as [$service,$identity,$old]) {
    $held=$service->links()->create(['managed'=>$old,'user_id'=>$admin->id,'remote_id'=>$identity]);
    check($sync->run($held) && $held->fresh()->managed===$old && !$changes, $service->driver.' protects grants during migration');
    $service->update(['policy'=>['mode'=>'normal']]);
    check($sync->run($held) && !$held->fresh()->managed && count($changes)===2,$service->driver.' revokes mapped grants after protection');
    $changes=[];
}
