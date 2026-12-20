<div class="d-flex align-items-center flex-grow-1 cs-summary">
    <div class="cs-icon border-right pr-3 mr-3">
        <i class="{{ $server->adapter()::ICON }} fa-fw" aria-hidden="true"></i>
    </div>
    <div class="cs-summary">
        <h2 class="h5 mb-1 text-uppercase">{{ $server->name }}</h2>
        @if($settings ?? false)
            <p class="mb-2">{{ $server->description }}</p>
            <i class="fas fa-circle cs-status {{ $server->enabled ? 'text-success' : 'text-muted' }}" aria-hidden="true"></i>{{ __('connectors::ui.'.($server->enabled ? 'enabled' : 'disabled')) }}
            <span class="border-left ml-2 pl-2">{{ __('connectors::ui.'.$server->driver) }}</span>
            <span class="border-left ml-2 pl-2">{{ __('connectors::ui.accounts') }} · {{ $server->links_count }}</span>
            <span class="border-left ml-2 pl-2">{{ __('connectors::ui.updated') }} · {{ $server->updated_at->format('Y-m-d H:i') }}</span>
            @if($server->failures)
                <span class="badge badge-warning">{{ __('connectors::ui.failed') }} · {{ $server->failures }}</span>
            @endif
        @else
            @php($state = !$link ? 'not_joined' : ($link->removing ? 'removing' : ($link->failed ? 'failed' : ($link->synced_at ? 'connected' : 'pending'))))
            <i aria-hidden="true" class="fas fa-circle cs-status {{ !$link ? 'text-muted' : ($state === 'connected' ? 'text-success' : 'text-warning') }}"></i>{{ __('connectors::ui.'.$state) }}
        @endif
    </div>
</div>
