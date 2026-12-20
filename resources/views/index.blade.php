@extends('connectors::layout', ['heading' => __('connectors::ui.platforms')])
@section('communications')
<div class="d-flex align-items-center flex-wrap justify-content-between mb-4">
    <p class="cs-intro mb-2">{{ __('connectors::ui.subtitle') }}</p>
    @can('communications.manage')
        <a class="btn btn-default mb-2" href="{{ route('connectors.settings') }}"><i class="fas fa-cog mr-1"></i> {{ __('connectors::ui.settings') }}</a>
    @endcan
</div>
<div class="row cs-grid">
    @forelse($servers as $server)
        @php($link = $server->links->first())
        <div class="col-12 col-md-6 col-xl-4 d-flex mb-2">
            <article class="card w-100">
                <div class="card-body d-flex flex-column">
                    @include('connectors::identity')
                    <p class="my-4 flex-grow-1">{{ $server->description }}</p>
                    <div class="d-flex cs-buttons">
                        @if($link)
                            <a class="btn btn-default" href="{{ route('connectors.info', $server) }}">{{ __('connectors::ui.info') }}</a>
                            @if($server->mode() === 'normal')
                            <a class="btn btn-outline-danger" href="{{ route('connectors.info', $server) }}#reset">{{ __('connectors::ui.reset') }}</a>
                            @endif
                        @elseif($server->mode() === 'preview')
                            <span class="btn btn-default disabled">{{ __('connectors::migration.preview') }}</span>
                        @elseif(!$server->joinable(auth()->user()))
                            <span class="btn btn-default disabled"><i class="fas fa-lock mr-1"></i> {{ __('connectors::ui.restricted') }}</span>
                        @elseif($server->adapter()::INVITE)
                            <a class="btn btn-primary" href="{{ route('connectors.info', $server) }}">{{ __('connectors::ui.join') }}</a>
                        @else
                            <form method="post" action="{{ route('connectors.join', $server) }}">
                                @csrf
                                <button class="btn btn-primary btn-block">{{ __('connectors::ui.join') }}</button>
                            </form>
                        @endif
                    </div>
                </div>
            </article>
        </div>
    @empty
        <div class="col-12"><div class="card"><div class="card-body">{{ __('connectors::ui.empty') }}</div></div></div>
    @endforelse
</div>
@endsection
