<section class="card"><div class="card-body">
    <h2 class="h5"><i class="fas fa-user-clock mr-2"></i>{{ __('connectors::migration.title') }}</h2>
    <div class="form-group">
        <label for="mode">{{ __('connectors::migration.mode') }}</label>
        <select id="mode" name="mode" class="form-control">
            @foreach(['normal', 'grant', 'preview'] as $value)
                <option value="{{ $value }}" @selected(old('mode', $server->mode()) === $value)>{{ __('connectors::migration.'.$value) }}</option>
            @endforeach
        </select>
        <small class="form-text text-muted">{{ __('connectors::migration.help') }}</small>
    </div>
    <div class="form-group" id="deadline">
        <label for="until">{{ __('connectors::migration.until') }}</label>
        <input type="datetime-local" class="form-control" id="until" name="until"
            value="{{ old('until', $server->mode() === 'grant' && !empty($server->policy['until']) ? gmdate('Y-m-d\TH:i', $server->policy['until']) : '') }}">
    </div>
    <div class="form-group">
        <label for="minutes">{{ __('connectors::migration.minutes') }}</label>
        <input type="number" min="0" max="525600" class="form-control" id="minutes" name="minutes" required value="{{ old('minutes', $server->policy['minutes'] ?? 0) }}">
        <div class="d-flex flex-wrap mt-1">
            @foreach([0, 1, 3, 7, 14, 30] as $days)
                <button type="button" data-grace="{{ $days * 1440 }}" class="btn btn-sm cs-secondary mr-1 mb-1">{{ $days ? $days.' '.__('connectors::migration.days') : __('connectors::migration.now') }}</button>
            @endforeach
        </div>
    </div>
    @foreach(['notify', 'unlinked'] as $field)
        <div class="custom-control custom-switch mt-2">
            <input type="hidden" name="{{ $field }}" value="0">
            <input class="custom-control-input" type="checkbox" value="1" name="{{ $field }}" id="{{ $field }}" @checked(old($field, $server->policy[$field] ?? false))>
            <label class="custom-control-label" for="{{ $field }}">{{ __('connectors::migration.'.$field) }}</label>
        </div>
    @endforeach
    @if($server->driver === 'discord')
        <div class="custom-control custom-switch mt-3">
            <input type="hidden" name="auto_unlinked" value="0">
            <input class="custom-control-input" type="checkbox" value="1" name="auto_unlinked" id="auto_unlinked"
                aria-describedby="auto_help" @checked(old('auto_unlinked', $server->automaticCleanup()))>
            <label class="custom-control-label" for="auto_unlinked">{{ __('connectors::migration.auto_unlinked') }}</label>
            <small id="auto_help" class="form-text text-muted">{{ __('connectors::migration.auto_help') }}</small>
        </div>
        <div class="custom-control custom-switch ml-3 mt-3">
            <input type="hidden" name="all_roles" value="0">
            <input class="custom-control-input" type="checkbox" value="1" name="all_roles" id="all_roles"
                aria-describedby="all_help" @checked(old('all_roles', $server->allDiscordRoles()))>
            <label class="custom-control-label" for="all_roles">{{ __('connectors::migration.all_roles') }}</label>
            <small id="all_help" class="form-text">{{ __('connectors::migration.all_help') }}</small>
        </div>
    @endif
    @if($server->exists)
        <a href="{{ route('connectors.migration', $server) }}" class="btn cs-secondary mt-3">{{ __('connectors::migration.dashboard') }}</a>
    @endif
</div></section>
