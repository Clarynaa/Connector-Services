@extends('connectors::layout', ['heading' => __('connectors::ui.settings')])
@section('communications')
<div class="d-flex align-items-center justify-content-between flex-wrap mb-3">
    <p class="cs-intro mb-2">{{ __('connectors::ui.configure_help') }}</p>
    <div class="dropdown mb-2">
        <button class="btn btn-primary dropdown-toggle" data-toggle="dropdown" aria-expanded="false">
            <i class="fas fa-plus mr-1"></i> {{ __('connectors::ui.add') }}
        </button>
        <div class="dropdown-menu dropdown-menu-right">
            @foreach(\SeatPlugins\ConnectorServices\Server::DRIVERS as $key => $class)
                <a class="dropdown-item" href="{{ route('connectors.create', $key) }}">
                    <i class="{{ $class::ICON }} fa-fw mr-2"></i> {{ __('connectors::ui.'.$key) }}
                </a>
            @endforeach
        </div>
    </div>
</div>
@forelse($servers as $server)
    <article class="card">
        <div class="card-body d-flex flex-column flex-sm-row align-items-sm-center">
            @include('connectors::identity', ['settings' => true])
            <div class="ml-sm-3 mt-3 mt-sm-0 text-sm-right">
                <div class="mb-2"><span class="badge badge-info">{{ __('connectors::migration.'.$server->mode()) }}</span></div>
                @include('connectors::force')
                <a class="btn cs-secondary mb-1" href="{{ route('connectors.migration', $server) }}">{{ __('connectors::migration.dashboard') }}</a>
                <a class="btn btn-primary mb-1" href="{{ route('connectors.edit', $server) }}">{{ __('connectors::ui.configure') }}</a>
            </div>
        </div>
    </article>
@empty
    <div class="card"><div class="card-body">{{ __('connectors::ui.empty') }}</div></div>
@endforelse
<a class="btn cs-secondary" href="{{ route('connectors.index') }}">{{ __('connectors::ui.platforms') }}</a>
@endsection
