@extends('connectors::layout', ['heading' => __('connectors::ui.menu')])
@section('communications')
<div class="row"><div class="col-xl-8">
    <article class="card"><div class="card-body">
        @include('connectors::identity')
        <p class="my-3">{{ $server->description }}</p>
        @if($server->mode() === 'preview')
            <p>{{ __('connectors::migration.preview') }}</p>
        @elseif(!$canJoin)
            <p>{{ __('connectors::ui.restricted') }}</p>
        @elseif($link && !$link->removing)
            <dl>
                <dt>{{ __('connectors::ui.account') }}</dt><dd>{{ $link->remote_id }}</dd>
                @if($server->driver === 'mumble' && $link->synced_at)
                    <dt>{{ __('connectors::ui.address') }}</dt><dd>{{ $server->credentials['address'] }}</dd>
                    <dt>{{ __('connectors::ui.password') }}</dt>
                    <dd><details><summary>{{ __('connectors::ui.show') }}</summary><code>{{ $link->secret }}</code></details></dd>
                @endif
                @if($link->synced_at)
                    <dt>{{ __('connectors::ui.synced') }}</dt><dd>{{ $link->synced_at->format('Y-m-d H:i') }}</dd>
                @endif
            </dl>
            @if($link->name_error)
                <p class="alert alert-warning">{{ __('connectors::ui.'.$link->name_error) }}</p>
            @elseif($link->failed)
                <p class="alert alert-warning">{{ __('connectors::ui.retry') }}</p>
            @endif
            @if($link->synced_at && $server->openUrl($link))
                <a href="{{ $server->openUrl($link) }}" rel="noopener noreferrer" target="_blank" class="btn btn-primary mr-2">
                    {{ __('connectors::ui.open', ['service' => __('connectors::ui.'.$server->driver)]) }}
                    <i class="fas fa-external-link-alt ml-1"></i>
                </a>
            @endif
            <form class="d-inline-block" method="post" action="{{ route('connectors.sync', $server) }}">
                @csrf
                <button class="btn btn-default">{{ __('connectors::ui.sync') }}</button>
            </form>
        @elseif(!$link)
            @if($server->adapter()::INVITE)
                <p>{{ __('connectors::ui.member') }}</p>
                @if($server->credentials['invite'] ?? null)
                    <a class="btn btn-default mb-3" href="{{ $server->credentials['invite'] }}" rel="noopener noreferrer" target="_blank">{{ __('connectors::ui.invite') }} <i class="fas fa-external-link-alt"></i></a>
                @endif
            @endif
            @if($server->driver === 'qq' && session("connectors.{$server->id}.expires", 0) > time())
                <form method="post" action="{{ route('connectors.verify', $server) }}" class="mb-3">
                    @csrf
                    <label for="otp">{{ __('connectors::ui.otp') }}</label>
                    <input class="form-control mb-2" name="otp" id="otp" autocomplete="one-time-code" inputmode="numeric" required>
                    <button class="btn btn-primary">{{ __('connectors::ui.verify') }}</button>
                </form>
            @endif
            <form method="post" action="{{ route('connectors.join', $server) }}">
                @csrf
                @if($server->driver === 'qq')
                    <label for="qq">{{ __('connectors::ui.qq_number') }}</label>
                    <input class="form-control mb-2" name="qq" id="qq" inputmode="numeric" required>
                @endif
                <button class="btn btn-primary">{{ __('connectors::ui.'.($server->driver === 'qq' ? 'send_code' : 'join')) }}</button>
            </form>
        @endif
    </div></article>
    @if($link && $server->mode() === 'normal')
        <div class="card" id="reset"><div class="card-body">
            <p>{{ __('connectors::ui.reset_help') }}</p>
            <form method="post" action="{{ route('connectors.reset', $server) }}">
                @csrf
                <button class="btn btn-outline-danger">{{ __('connectors::ui.reset') }}</button>
            </form>
        </div></div>
    @endif
    <a href="{{ route('connectors.index') }}" class="btn btn-default">{{ __('connectors::ui.platforms') }}</a>
</div></div>
@endsection
