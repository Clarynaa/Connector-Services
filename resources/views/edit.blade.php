@extends('connectors::layout', ['heading' => __('connectors::ui.settings')])
@section('communications')
<form method="post" action="{{ $server->exists ? route('connectors.update', $server) : route('connectors.store', $server->driver) }}">
    @csrf
    @if($server->exists)
        @method('PUT')
    @endif
    <div class="row">
        <div class="col-lg-6">
            <section class="card"><div class="card-body">
                <h2 class="h5 mb-3"><i class="{{ $adapter::ICON }} mr-2"></i>{{ __('connectors::ui.'.$server->driver) }}</h2>
                <div class="form-group">
                    <label for="name">{{ __('connectors::ui.name') }}</label>
                    <input id="name" name="name" class="form-control" required maxlength="80" value="{{ old('name', $server->name) }}">
                </div>
                <div class="form-group">
                    <label for="description">{{ __('connectors::ui.description') }}</label>
                    <textarea id="description" name="description" class="form-control" maxlength="500" rows="3">{{ old('description', $server->description) }}</textarea>
                </div>
                <div class="form-group">
                    <label for="target">{{ __('connectors::ui.target_'.$server->driver) }}</label>
                    <input id="target" name="target" class="form-control" required value="{{ old('target', $server->target) }}" @readonly($server->exists)>
                </div>
                @foreach($adapter::FIELDS as $key)
                    <div class="form-group">
                        <label for="{{ $key }}">{{ __('connectors::ui.'.$key) }}</label>
                        <input id="{{ $key }}" name="{{ $key }}" class="form-control" required value="{{ old($key, $server->credentials[$key] ?? '') }}">
                    </div>
                @endforeach
                @if($adapter::INVITE)
                    <div class="form-group">
                        <label for="invite">{{ __('connectors::ui.invite') }} (HTTPS)</label>
                        <input id="invite" name="invite" type="url" class="form-control" value="{{ old('invite', $server->credentials['invite'] ?? '') }}">
                    </div>
                @endif
                @foreach($adapter::SECRETS as $key)
                    <div class="form-group">
                        <label for="{{ $key }}">{{ __('connectors::ui.'.($key === 'token' ? 'token_'.$server->driver : $key)) }}</label>
                        <input type="password" id="{{ $key }}" name="{{ $key }}" autocomplete="new-password" class="form-control" @required(!$server->exists)>
                    </div>
                @endforeach
                @if($server->exists)
                    <p class="text-muted">{{ __('connectors::ui.keep') }}</p>
                @endif
                @if($adapter instanceof \SeatPlugins\ConnectorServices\Drivers\OAuth)
                    <label for="callback">{{ __('connectors::ui.callback') }}</label>
                    @if($server->exists)
                        <input id="callback" class="form-control" readonly value="{{ route('connectors.callback', $server) }}">
                    @else
                        <p>{{ __('connectors::ui.after_save') }}</p>
                    @endif
                @endif
            </div></section>
            @include('connectors::controls')
        </div>
        <div class="col-lg-6">
            <section class="card"><div class="card-body">
                <h2 class="h5">{{ __('connectors::ui.access') }}</h2>
                <p>{{ __('connectors::ui.permissions') }}</p>
                @can('global.superuser')
                    <a class="btn btn-default mb-3" href="{{ route('seatcore::configuration.access.roles') }}">{{ __('connectors::ui.access') }} <i class="fas fa-arrow-right ml-1"></i></a>
                @endcan
                <div class="custom-control custom-switch">
                    <input type="hidden" name="enabled" value="0">
                    <input class="custom-control-input" name="enabled" type="checkbox" id="enabled" value="1" @checked(old('enabled', $server->enabled))>
                    <label class="custom-control-label" for="enabled">{{ __('connectors::ui.enabled') }}</label>
                </div>
                <small class="form-text text-muted">{{ __('connectors::ui.disable_help') }}</small>
                <div class="custom-control custom-switch mt-3">
                    <input type="hidden" name="sync_names" value="0">
                    <input class="custom-control-input" name="sync_names" type="checkbox" id="sync_names" value="1" @checked(old('sync_names', $server->sync_names))>
                    <label class="custom-control-label" for="sync_names">{{ __('connectors::ui.sync_names') }}</label>
                </div>
                <small class="form-text text-muted">{{ __('connectors::ui.name_'.$server->driver) }}</small>
            </div></section>
            <section class="card"><div class="card-body">
                <h2 class="h5">{{ __('connectors::ui.bindings') }}</h2>
                <p>{{ __('connectors::ui.hint_'.$server->driver) }}</p>
                @if($adapter::AUTO_ROLES)
                    <p class="text-muted">{{ __('connectors::ui.auto_help') }}</p>
                @endif
                <div class="row">
                    <div class="col-5 font-weight-bold">{{ __('connectors::ui.squad') }}</div>
                    <div class="col-7 font-weight-bold">{{ __('connectors::ui.role') }}</div>
                </div>
                <div id="cs-bindings">
                    @foreach(old('bindings', $server->bindings) ?: [[]] as $i => $binding)
                        @include('connectors::binding')
                    @endforeach
                </div>
                <template id="cs-template">@include('connectors::binding', ['i' => 'INDEX', 'binding' => []])</template>
                <button type="button" class="btn btn-default btn-sm" id="cs-add"><i class="fas fa-plus mr-1"></i>{{ __('connectors::ui.add_binding') }}</button>
            </div></section>
        </div>
    </div>
    <div class="mb-4">
        <button type="submit" class="btn btn-primary cs-action mb-2">{{ __('connectors::ui.save') }}</button>
        <a class="btn btn-default mb-2" href="{{ route('connectors.settings') }}">{{ __('connectors::ui.settings') }}</a>
    </div>
</form>
@if($server->exists && !$server->enabled)
    <form method="post" action="{{ route('connectors.delete', $server) }}" class="pb-4">
        @csrf
        @method('DELETE')
        <p>{{ __('connectors::ui.drain') }}</p>
        <button class="btn btn-outline-danger" @disabled($server->links()->exists())>{{ __('connectors::ui.delete') }}</button>
    </form>
@endif
@endsection
@push('javascript')
<script>
(() => {
    const mode = document.getElementById('mode');
    const showDeadline = () => {
        document.getElementById('deadline').hidden = mode.value !== 'grant';
        document.getElementById('until').disabled = mode.value !== 'grant';
    };
    showDeadline();
    mode.addEventListener('change', showDeadline);
    document.querySelectorAll('[data-grace]').forEach(button => button.addEventListener('click', () => {
        document.getElementById('minutes').value = button.dataset.grace;
    }));
    const automatic = document.getElementById('auto_unlinked');
    const allRoles = document.getElementById('all_roles');
    if (automatic && allRoles) {
        const updateScope = () => {
            allRoles.disabled = !automatic.checked;
            if (allRoles.disabled) allRoles.checked = false;
        };
        updateScope();
        automatic.addEventListener('change', updateScope);
    }
    const rows = document.getElementById('cs-bindings');
    const showMode = row => {
        const toggle = row.querySelector('[data-auto]');
        if (!toggle) return;
        const input = row.querySelector('[data-role]');
        const squad = row.querySelector('select');
        if (squad.value === '0') toggle.checked = false;
        const create = row.querySelector('[data-create]');
        if (create) {
            if (squad.value === '0' || toggle.checked) create.checked = false;
            create.disabled = squad.value === '0' || toggle.checked;
        }
        toggle.disabled = squad.value === '0' || !!create?.checked;
        input.disabled = toggle.checked;
        const selected = squad.selectedOptions[0];
        if (toggle.checked) {
            if (input.dataset.previous === undefined) input.dataset.previous = input.value;
            input.value = (selected?.defaultSelected && input.dataset.reference) || selected?.text || '';
        } else if (input.dataset.previous !== undefined) {
            input.value = input.dataset.previous;
            delete input.dataset.previous;
        }
        const label = row.querySelector('[data-label]');
        if (label) label.hidden = toggle.checked || input.value !== input.defaultValue;
        const status = row.querySelector('[data-result]');
        if (status) status.hidden = !toggle.checked || !selected?.defaultSelected;
    };
    rows.querySelectorAll('[data-binding]').forEach(showMode);
    rows.addEventListener('input', event => {
        if (event.target.matches('[data-role]')) showMode(event.target.closest('[data-binding]'));
    });
    rows.addEventListener('change', event => showMode(event.target.closest('[data-binding]')));
    let counter = rows.children.length;
    document.getElementById('cs-add').addEventListener('click', () => {
        if (rows.children.length >= 40) return;
        const fragment = document.getElementById('cs-template').content.cloneNode(true);
        while (rows.querySelector('[name="bindings[' + counter + '][role]"]')) counter++;
        fragment.querySelectorAll('[name]').forEach(field => field.name = field.name.replace('INDEX', counter));
        rows.appendChild(fragment);
        showMode(rows.lastElementChild);
        rows.lastElementChild.querySelector('select').focus();
    });
    rows.addEventListener('click', event => {
        const button = event.target.closest('[data-remove]');
        if (button) button.closest('.row').remove();
    });
})();
</script>
@endpush
