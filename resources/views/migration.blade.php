@extends('connectors::layout', ['heading' => __('connectors::migration.dashboard')])
@section('communications')
<div class="card"><div class="card-body">
    <div class="d-flex align-items-center justify-content-between flex-wrap">
        <h2 class="h4"><i class="{{ $server->adapter()::ICON }} mr-2"></i>{{ $server->name }}</h2>
        <div>
            <a href="{{ route('connectors.settings') }}" class="btn cs-secondary mb-1">{{ __('connectors::ui.settings') }}</a>
            <a href="{{ route('connectors.edit', $server) }}" class="btn btn-primary mb-1">{{ __('connectors::ui.configure') }}</a>
            @include('connectors::force')
        </div>
    </div>
    <span class="badge badge-info">{{ __('connectors::migration.'.$server->mode()) }}</span>
    @if(!$server->enabled)<span class="badge badge-secondary">{{ __('connectors::ui.disabled') }}</span>@endif
    @if($server->mode() === 'grant' && !empty($server->policy['until']))
        · {{ gmdate('Y-m-d H:i', $server->policy['until']) }} UTC
    @endif
    · {{ $server->grace() ? \Carbon\CarbonInterval::seconds($server->grace())->cascade()->locale(app()->getLocale())->forHumans() : __('connectors::migration.now') }}
    @if($last)
        <span class="ml-2">{{ __('connectors::migration.force') }} · {{ $last[0] === 'failed' ? __('connectors::ui.failed') : __('connectors::migration.'.$last[0]) }} · {{ $last[1] }} UTC</span>
    @endif
    <p class="mt-2 mb-0 text-muted">{{ __('connectors::migration.force_help') }}</p>
</div></div>
@if($server->allDiscordRoles())
    <div class="alert alert-warning"><strong>{{ __('connectors::migration.all_removable') }}</strong><br>
        {{ __('connectors::migration.all_help') }}</div>
@endif
<div class="row">
    @foreach(['linked' => count($rows), 'pending' => $pending + $jobs->count(), 'outside' => isset($members) ? count($members) : '—'] as $key => $total)
        <div class="col-md-4"><div class="card"><div class="card-body d-flex justify-content-between align-items-center">
            <span>{{ __('connectors::migration.'.$key) }}</span><strong class="h4 m-0">{{ $total }}</strong>
        </div></div></div>
    @endforeach
</div>
<div class="card">
    <div class="card-header"><h3 class="card-title">{{ __('connectors::migration.plan') }}</h3></div>
    <div class="card-body">
        <p class="text-muted">{{ __('connectors::migration.plan_help') }}</p>
        @foreach($targets as $squad => $name)
            <span class="badge badge-secondary">{{ __('connectors::ui.squad') }} #{{ $squad }} → {{ $name }}</span>
        @endforeach
    </div>
    <div class="table-responsive">
        <table class="table table-hover mb-0">
            <thead><tr><th>SeAT</th><th>{{ __('connectors::ui.account') }}</th><th>{{ __('connectors::migration.wanted') }}</th><th>{{ __('connectors::migration.remove') }}</th></tr></thead>
            <tbody>
            @forelse($rows as $row)
                <tr>
                    <td>{{ $row['user'] }} @if($row['failed'])<span class="badge badge-warning">{{ __('connectors::ui.failed') }}</span>@endif</td>
                    <td>{{ $row['remote'] }} @if($row['name'])<br><small>→ {{ $row['name'] }}</small>@endif</td>
                    <td>{{ implode(', ', array_map($label, $row['wanted'])) ?: '—' }}</td>
                    <td>
                    @forelse($row['due'] as $key => $due)
                        <div>{{ $key === 'account' ? __('connectors::migration.unlink') : $label(substr($key, 5)) }}
                            @if($key === 'account' && $server->enabled && $server->allDiscordRoles())
                                · {{ __('connectors::migration.all_removable') }}
                            @endif
                            @include('connectors::due')
                        </div>
                    @empty — @endforelse
                    </td>
                </tr>
            @empty
                <tr><td colspan="4">—</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>
<div class="card"><div class="card-body">
    <h3 class="h5">{{ __('connectors::migration.outside') }}</h3>
    @if($server->allDiscordRoles())
        <p>{{ __('connectors::migration.all_help') }}</p>
    @elseif($server->automaticCleanup())
        <p class="alert alert-warning"><strong>{{ __('connectors::migration.auto_unlinked') }}</strong><br>
            {{ __('connectors::migration.auto_help') }}</p>
    @else
        <p>{{ __('connectors::migration.safe') }}</p>
    @endif
    @foreach($jobs as $job)
        <form method="post" action="{{ route('connectors.cancel', [$server, $job->id]) }}" class="mb-2">
            @csrf @method('DELETE')
            {{ $job->name }} ({{ $job->member }}) · {{ $label($job->role) }}
            @include('connectors::due', ['due' => $job->due($server)])
            @if($job->failed)<span class="badge badge-warning">{{ __('connectors::ui.failed') }}</span>@endif
            @if($job->automatic)
                <span class="badge badge-warning">{{ __('connectors::migration.automatic') }}</span>
            @else
                <button class="btn btn-sm cs-secondary">{{ __('connectors::migration.cancel') }}</button>
            @endif
        </form>
    @endforeach
    <form method="post" action="{{ route('connectors.roster', $server) }}">
        @csrf
        <button class="btn cs-secondary"><i class="fas fa-users mr-1"></i>{{ __('connectors::migration.scan') }}</button>
    </form>
    @if($error)
        <p class="alert alert-warning mt-2">{{ __('connectors::migration.unavailable') }}
            @if($server->driver === 'discord') {{ __('connectors::migration.intent') }} @endif
        </p>
    @endif
    @if(isset($members))
        @php($selectable = $server->enabled && !$server->automaticCleanup() && !empty($server->policy['unlinked']) && $server->mode() !== 'preview')
        <form method="post" action="{{ route('connectors.approve', $server) }}">
            @csrf
            <div class="table-responsive">
                <table class="table mt-3">
                    <thead><tr><th>{{ __('connectors::ui.account') }}</th><th>{{ __('connectors::ui.role') }}</th></tr></thead>
                    <tbody>
                    @foreach($members as $member)
                        <tr><td>{{ $member['name'] }} · {{ $member['id'] }}</td><td>
                        @forelse($member['roles'] as $role)
                            <label class="mr-3">
                                @if($selectable)
                                    <input type="checkbox" name="selections[]" value="{{ \SeatPlugins\ConnectorServices\Cleanup::choice($member, $role) }}">
                                @endif
                                {{ $label($role) }}
                            </label>
                        @empty — @endforelse
                        </td></tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            @if($selectable && count($members))
                <label><input type="checkbox" name="confirm" value="1" required> {{ __('connectors::migration.confirm') }}</label>
                <button class="btn btn-outline-danger ml-2">{{ __('connectors::migration.approve') }}</button>
            @endif
        </form>
    @endif
</div></div>
@endsection
