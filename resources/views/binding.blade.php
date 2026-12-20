@php($entry = !empty($binding['auto']) ? $mapped->get($binding['squad'] ?? 0) : null)
<div class="row mb-3" data-binding>
    <div class="col-5">
        <select name="bindings[{{ $i }}][squad]" class="form-control" aria-label="{{ __('connectors::ui.squad') }}">
            <option value="0">{{ __('connectors::ui.all') }}</option>
            @if(!empty($binding['squad']) && !$squads->has($binding['squad']))
                <option value="{{ $binding['squad'] }}" selected>{{ __('connectors::ui.unknown_squad') }}</option>
            @endif
            @foreach($squads as $id => $name)
                <option value="{{ $id }}" @selected(($binding['squad'] ?? 0) == $id)>{{ $name }}</option>
            @endforeach
        </select>
    </div>
    <div class="col-7">
        <div class="input-group">
            <input data-role data-reference="{{ $entry?->role }}" @disabled(!empty($binding['auto'])) name="bindings[{{ $i }}][role]" class="form-control" aria-label="{{ __('connectors::ui.role') }}" value="{{ $binding['role'] ?? '' }}">
            <div class="input-group-append">
                <button type="button" class="btn btn-outline-danger" data-remove aria-label="{{ __('connectors::ui.delete') }}"><i class="fas fa-times"></i></button>
            </div>
        </div>
        @if($server->driver === 'discord')
            @if(!empty($binding['label']))
                <small class="text-muted" data-label>{{ __('connectors::ui.discord_bound', ['name' => $binding['label']]) }}</small>
            @endif
            <label class="font-weight-normal mt-1 mb-0 d-block">
                <input type="checkbox" data-create name="bindings[{{ $i }}][create]" value="1" @checked(!empty($binding['create']))>
                {{ __('connectors::ui.discord_create') }}
            </label>
            @if($message = session('errors')?->first("bindings.$i.role"))
                <small class="d-block text-danger">{{ $message }}</small>
            @endif
        @endif
        @if($adapter::AUTO_ROLES)
            <label class="font-weight-normal mt-1 mb-0">
                <input type="checkbox" data-auto name="bindings[{{ $i }}][auto]" value="1" @checked(!empty($binding['auto']))>
                {{ __('connectors::ui.auto_role') }}
            </label>
            @if(!empty($binding['auto']))
                <div data-result>
                    @if($entry?->failed)
                        <small class="text-warning">{{ __('connectors::ui.auto_failed') }}</small>
                    @elseif(!$entry?->role)
                        <small class="text-muted">{{ __('connectors::ui.pending') }}</small>
                    @endif
                </div>
            @endif
        @endif
    </div>
</div>
