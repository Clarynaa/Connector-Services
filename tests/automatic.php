<?php

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use SeatPlugins\ConnectorServices\{Cleanup, Server};

// Use the same command, queued job and settings controller as the manual migration tests.
Carbon::setTestNow(Carbon::parse('2027-01-05 00:00:00 UTC'));
$normal = ['mode'=>'normal', 'minutes'=>'60', 'unlinked'=>'0', 'until'=>null] + $attrs;
$automatic = ['auto_unlinked'=>'1'] + $normal;
$settings->update(form($normal), $migrating);
$members[$person] = [$third];
$members[$visitor] = [$second,$third];
$requests = [];
commandTest($filter,0);
check(!$requests && !$migrating->automaticCleanup(), 'Normal alone never scans Discord without opt-in');
check(!str_contains($settings->create('slack')->render(),'name="auto_unlinked"'), 'Discord setting hidden on other platforms');
$settings->update(form(['mode'=>'grant']+$automatic),$migrating);
commandTest($filter,0);
check($migrating->fresh()->automaticCleanup() && !$requests && !$migrating->cleanups()->exists(), 'grant only never starts automatic timers');
$settings->update(form(['mode'=>'preview']+$automatic),$migrating);
commandTest($filter,0);
$settings->update(form($automatic),$migrating);
commandTest($filter+['--preview'=>true],0);
check(!$requests && !$migrating->cleanups()->exists(), 'preview never reads Discord or starts automatic timers');
$screen->show(form(),$migrating);
check(!$migrating->cleanups()->exists(), 'read platform members remains read only');
$queued->handle();
$job = $migrating->cleanups()->sole();
check($job->automatic && $job->member===$visitor && $job->role===$second && $job->due($migrating)===now()->timestamp+3600,
    'Force Sync discovers mapped guest role without approval and starts grace');
$html = $screen->show(form(),$migrating)->getContent();
check(str_contains($html,'Automatic') && !str_contains($html,'name="selections[]"'), 'dashboard labels automatic jobs and hides manual choices');
Carbon::setTestNow(now()->addMinutes(30));
$members[$visitor][]=$binding;
commandTest($filter,0);
check($migrating->cleanups()->count()===2 && $job->fresh()->approved===$job->approved,'new role receives independent grace without extending first timer');
Carbon::setTestNow(now()->addMinutes(30));
commandTest($filter,0);
check($members[$visitor]===[$third,$binding] && $members[$owner]===[$second] && $members[$machine]===[$second],
    'only due mapped role removed, owner, bot and unrelated role untouched');
$joined=$migrating->links()->create(['user_id'=>$admin->id,'remote_id'=>$visitor,'managed'=>[$binding]]);
Carbon::setTestNow(now()->addMinutes(30));
commandTest($filter,0);
check(!$migrating->cleanups()->exists() && $members[$visitor]===[$third,$binding], 'linking during automatic grace prevents removal');
$joined->delete();
commandTest($filter,0);
check($migrating->cleanups()->sole()->approved===now()->timestamp,'unlinked again starts a fresh timer');
$members[$visitor]=[$third];
commandTest($filter,0);
check(!$migrating->cleanups()->exists(),'a role removed externally cancels its timer');
$members[$visitor]=[$binding,$second,$third];
commandTest($filter,0);
$settings->update(form(['bindings'=>[['squad'=>0,'role'=>$binding]]]+$automatic),$migrating);
check($migrating->cleanups()->sole()->role===$binding, 'removing a binding cancels its automatic timer');
$settings->update(form(['unlinked'=>'1']+$normal),$migrating);
check(!$migrating->cleanups()->exists() && !$migrating->automaticCleanup(),'disabling automatic cleanup cancels its pending jobs');
$screen->approve(form($selection),$migrating);
$settings->update(form(['unlinked'=>'1']+$automatic),$migrating);
commandTest($filter,0);
check($migrating->cleanups()->count()===2 && $migrating->cleanups()->where('automatic',false)->sole()->role===$second,
    'manual approval retained without duplicate automatic job');
$settings->update(form(['unlinked'=>'1']+$normal),$migrating);
check(!$migrating->cleanups()->sole()->automatic, 'manual approval survives switching automatic cleanup off');
$settings->update(form(['minutes'=>0]+$automatic),$migrating);
$queued->handle();
check($members[$visitor]===[$third] && !$migrating->cleanups()->exists(), 'zero grace removes all discovered mapped roles on the first Force Sync');
check(!array_filter($requests,fn($r)=>str_starts_with($r,'DELETE') && !str_contains($r,"/members/$visitor/roles/")),
    'automatic cleanup never deletes members, other accounts or role definitions');

$members[$visitor]=[$binding,$second,$third];
$denial=403;
$noRoster=true;
$deletes=[];
Http::swap(new Illuminate\Http\Client\Factory());
Http::preventStrayRequests();
Http::fake(function ($request) use ($target,$binding,$second,$owner,$visitor,&$members,&$denial,&$noRoster,&$deletes) {
    $path = parse_url($request->url(), PHP_URL_PATH);
    $root="/api/v10/guilds/$target";
    if ($path===$root) return Http::response(['owner_id'=>$owner]);
    if ($path==="$root/roles") return Http::response([['id'=>$binding,'name'=>'Base'],['id'=>$second,'name'=>'FC']]);
    if ($path==="$root/members") {
        if ($noRoster) return Http::response([],403);
        return Http::response([['user'=>['id'=>$visitor,'username'=>'guest'],'roles'=>$members[$visitor]]]);
    }
    if ($path==="$root/members/$visitor" && $request->method()==='GET') return Http::response(['roles'=>$members[$visitor]]);
    if ($request->method()==='DELETE' && str_starts_with($path,"$root/members/$visitor/roles/")) {
        $role=basename($path);
        $deletes[]=$role;
        if ($denial && $role===$binding) return Http::response([],$denial);
        $members[$visitor]=array_values(array_diff($members[$visitor],[$role]));
        return Http::response('',204);
    }
    return Http::response([],400);
});
commandTest($filter,1);
check(!$deletes && !$migrating->cleanups()->exists() && str_contains($screen->show(form(),$migrating)->getContent(),'Server Members Intent'),
    'roster failure leaves Discord untouched and displays intent guidance');
$noRoster=false;
commandTest($filter,1);
check($members[$visitor]===[$binding,$third] && $migrating->cleanups()->sole()->failed, 'denied automatic removal does not block independent roles');
$denial=0;
commandTest($filter,0);
check($members[$visitor]===[$third] && !$migrating->cleanups()->exists(), 'denied automatic removal retries successfully');
$members[$visitor]=[$binding,$second,$third];
$denial=429;
$deletes=[];
commandTest($filter,1);
check($deletes===[$binding] && $migrating->cleanups()->count()===2, 'rate limit stops the batch and preserves outstanding jobs');
$denial=0;
commandTest($filter,0);
check($members[$visitor]===[$third], 'rate limited cleanup resumes next pass');
$settings->update(form(['enabled'=>'0']+$normal),$migrating);

// Existing approvals on the previous schema cannot become automatic or disappear.
$automaticMigration->down();
$manual=$migrating->cleanups()->create(['member'=>$visitor,'role'=>$binding,'name'=>'guest','approved'=>now()->timestamp]);
$automaticMigration->up();
check($manual->fresh()->automatic===false,'upgrade preserves old approvals as manual');
$migrating->cleanups()->create(['member'=>$visitor,'role'=>$second,'name'=>'guest','approved'=>now()->timestamp,'automatic'=>true]);
$automaticMigration->down();
check($migrating->cleanups()->sole()->id===$manual->id,'downgrade drops automatic jobs and keeps manual approvals');
$automaticMigration->up();
$manual->delete();
Carbon::setTestNow();
