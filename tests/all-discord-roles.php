<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use SeatPlugins\ConnectorServices\Cleanup;

Carbon::setTestNow(Carbon::parse('2027-02-01 00:00:00 UTC'));
$all = ['all_roles'=>'1'] + $automatic;
$managedRole = '333333333333333334';
$pendingId = '222222222222222224';
$systemId = '222222222222222225';
$members = [
    $person=>[$second,$third], $visitor=>[$binding,$third,$managedRole,$target],
    $machine=>[$third], $owner=>[$third], $pendingId=>[$third], $systemId=>[$third],
];
$deniedRole = null;
$deletes = [];
$unexpected = [];
$onFetch = null;
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(function ($request) use ($target,$binding,$second,$third,$managedRole,$owner,$machine,$pendingId,$systemId,
    &$members,&$deniedRole,&$deletes,&$unexpected,&$onFetch) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    $root="/api/v10/guilds/$target";
    $row = fn ($id) => [
        'user'=>['id'=>(string)$id,'username'=>'pilot'.$id,'bot'=>(string)$id===$machine,'system'=>(string)$id===$systemId],
        'pending'=>(string)$id===$pendingId, 'roles'=>$members[$id],
    ];
    if ($request->method()==='GET') {
        if ($path===$root) return Http::response(['owner_id'=>$owner]);
        if ($path==="$root/roles") return Http::response([
            ['id'=>$target,'name'=>'@everyone','managed'=>false],
            ['id'=>$binding,'name'=>'Member','managed'=>false],
            ['id'=>$second,'name'=>'FC','managed'=>false],
            ['id'=>$third,'name'=>'Guests & Moderators','managed'=>false],
            ['id'=>$managedRole,'name'=>'Integration','managed'=>true],
        ]);
        if ($path==="$root/members") return Http::response(array_map($row,array_keys($members)));
        if (preg_match("~^$root/members/([0-9]+)$~",$path,$parts)) {
            if ($onFetch) $onFetch();
            return Http::response($row($parts[1]));
        }
    }
    if (preg_match("~^$root/members/([0-9]+)/roles/([0-9]+)$~",$path,$parts)) {
        [, $id,$role]=$parts;
        if ($request->method()==='DELETE') {
            $deletes[]=[$id,$role];
            if ($role===$deniedRole) return Http::response(['code'=>50013],403);
            $members[$id]=array_values(array_diff($members[$id],[$role]));
            return Http::response('',204);
        }
        if ($request->method()==='PUT') {
            $members[$id][]=$role;
            return Http::response('',204);
        }
    }
    $unexpected[]=$request->method().' '.$path;
    return Http::response([],400);
});
$settings->update(form(['auto_unlinked'=>'0']+$all),$migrating);
check(!$migrating->fresh()->allDiscordRoles(), 'all roles requires both switches');
$settings->update(form($automatic),$migrating);
check(!$migrating->fresh()->allDiscordRoles() && Cleanup::unlinked($migrating)[$visitor]['roles']===[$binding],
    'upgrading a mapped-only server keeps the existing scope');
$settings->update(form(['mode'=>'preview']+$all),$migrating);
check($migrating->fresh()->allDiscordRoles() && str_contains($settings->edit($migrating)->render(),'Also remove unmapped'),
    'Discord-only expanded scope saved and visible');
check(!str_contains($settings->create('mumble')->render(),'name="all_roles"'), 'Mumble has no expanded role setting');
$linked=$migrating->links()->create(['user_id'=>$admin->id,'remote_id'=>$person,'managed'=>[$second]]);
$html=$screen->show(form(),$migrating)->getContent();
check(str_contains($html,'Guests &amp; Moderators ('.$third.')') && !str_contains($html,$managedRole),
    'preview displays the actual unmapped role name, escapes it and omits integration roles');
commandTest($filter,0);
$settings->update(form(['mode'=>'grant']+$all),$migrating);
commandTest($filter,0);
check(!$deletes && !$migrating->cleanups()->exists(), 'expanded scope honors preview and grant only');
$settings->update(form($all),$migrating);
$queued->handle();
check($migrating->cleanups()->count()===2 && $migrating->cleanups()->where('member',$visitor)->count()===2 && !$deletes,
    'expanded Force Sync schedules only eligible human grants and respects grace');
$settings->update(form($automatic),$migrating);
check($migrating->cleanups()->sole()->role===$binding, 'returning to mapped-only cancels unmapped timers');
$settings->update(form($all),$migrating);
commandTest($filter,0);
Carbon::setTestNow(now()->addHour());
$queued->handle();
check($members[$visitor]===[$managedRole,$target] && !$migrating->cleanups()->exists(),
    'unlinked guest loses mapped and unmapped roles but keeps integrations and everyone');
check($members[$machine]===[$third] && $members[$owner]===[$third] && $members[$pendingId]===[$third] && $members[$systemId]===[$third],
    'owner, bot, pending and system members are protected');
check($members[$person]===[$third,$binding] && $linked->fresh(), 'squad-only loss leaves the eligible member’s unrelated role intact');
$admin->update(['active'=>false]);
commandTest($filter,0);
check($members[$person]===[$third,$binding] && $linked->fresh()->losses, 'full access loss waits through the account grace period');
$admin->update(['active'=>true]);
commandTest($filter,0);
check(!$linked->fresh()->losses && $members[$person]===[$third,$binding], 'eligibility restored during grace cancels expanded removal');
$admin->update(['active'=>false]);
commandTest($filter,0);
Carbon::setTestNow(now()->addHour());
$deniedRole=$third;
commandTest($filter,1);
check($members[$person]===[$third] && $linked->fresh()->failed && !$linked->fresh()->removing,
    'hierarchy failure stays visible while other role removals continue');
$deniedRole=null;
commandTest($filter,0);
check(!$members[$person] && !$linked->fresh(), 'retry removes the remaining unrelated role without a second grace period');
$members[$person]=[$third];
$linked=$migrating->links()->create(['user_id'=>$admin->id,'remote_id'=>$person,'managed'=>[]]);
$settings->update(form(['minutes'=>0,'bindings'=>[]]+$all),$migrating);
commandTest($filter,0);
check(!$members[$person] && !$linked->fresh(), 'departure works without any bindings or journaled roles');
$members[$visitor]=[$third];
$onFetch=function () use ($migrating) {
    $migrating->update(['policy'=>['all_roles'=>false]+$migrating->policy]);
};
commandTest($filter,1);
$onFetch=null;
check($members[$visitor]===[$third], 'turning off expanded scope during a Discord read blocks the pending deletion');
commandTest($filter,0);
check(!$migrating->cleanups()->exists(), 'narrowed scope discards stale automatic jobs');
$settings->update(form(['minutes'=>0,'bindings'=>[]]+$all),$migrating);
$members[$visitor]=[];
$members[$person]=[$third];
$linked=$migrating->links()->create(['user_id'=>$admin->id,'remote_id'=>$person,'managed'=>[]]);
$deniedRole=$third;
commandTest($filter,1);
$admin->update(['active'=>true]);
$deniedRole=null;
commandTest($filter,0);
check($members[$person]===[$third] && $linked->fresh() && !$linked->fresh()->failed,
    'an account that regained access before retry keeps unrelated roles');
$admin->update(['active'=>false]);
$onFetch=function () use ($admin) {
    $admin->update(['active'=>true]);
};
commandTest($filter,1);
$onFetch=null;
check($members[$person]===[$third] && $linked->fresh(), 'access restored during the live Discord check prevents deletion');
commandTest($filter,0);
$settings->update(form(['enabled'=>'0','minutes'=>0]+$all),$migrating);
commandTest($filter,0);
check($members[$person]===[$third] && !$linked->fresh(), 'disabling a connector never triggers a guild-wide role purge');
check(!$unexpected, 'expanded cleanup never kicks, bans, replaces the role list or deletes role definitions');
Carbon::setTestNow();
