<?php

namespace SeatPlugins\ConnectorServices\Http;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Validator};
use Illuminate\Validation\{Rule, ValidationException};
use SeatPlugins\ConnectorServices\Drivers\Discord;
use Seat\Web\Models\Acl\Permission;
use Seat\Web\Models\Squads\Squad;
use SeatPlugins\ConnectorServices\Server;

class SettingsController
{
    public function index()
    {
        $servers = Server::withCount(['links', 'links as failures' => fn ($q) => $q->where('failed', true)])
            ->orderBy('id')->get();
        return view('connectors::settings', compact('servers'));
    }

    private function make(string $driver): Server
    {
        abort_unless(isset(Server::DRIVERS[$driver]), 404);
        return new Server(['driver' => $driver, 'enabled' => true, 'bindings' => [], 'credentials' => []]);
    }

    public function create(string $driver)
    {
        return $this->edit($this->make($driver));
    }

    public function edit(Server $server)
    {
        $squads = Squad::withoutGlobalScopes()->orderBy('name')->pluck('name', 'id');
        $adapter = $server->adapter();
        $mapped = $server->exists && $server->hasAutoRoles()
            ? $server->squadRoles()->get()->keyBy('squad_id') : collect();
        return view('connectors::edit', compact('server', 'adapter', 'squads', 'mapped'));
    }

    public function store(Request $request, string $driver)
    {
        return $this->update($request, $this->make($driver));
    }

    public function update(Request $request, Server $server)
    {
        $adapter = $server->adapter();
        $fields = $adapter::FIELDS;
        $credentials = $server->credentials;
        $rules = [
            'name' => 'required|string|max:80',
            'description' => 'nullable|string|max:500',
            'enabled' => 'required|boolean',
            'sync_names' => 'sometimes|boolean',
            'mode' => 'sometimes|required|in:normal,grant,preview',
            'minutes' => 'required_with:mode|integer|between:0,525600',
            'until' => 'nullable|date_format:Y-m-d\TH:i',
            'notify' => 'sometimes|boolean',
            'unlinked' => 'sometimes|boolean',
            'auto_unlinked' => $adapter instanceof Discord ? 'sometimes|boolean' : 'prohibited',
            'all_roles' => $adapter instanceof Discord ? 'sometimes|boolean' : 'prohibited',
            'bindings' => 'nullable|array|max:40',
            'bindings.*' => 'array:squad,role,auto,create',
            'bindings.*.create' => $adapter instanceof Discord ? 'sometimes|boolean' : 'prohibited',
            'bindings.*.auto' => $adapter::AUTO_ROLES ? 'sometimes|boolean' : 'prohibited',
            'bindings.*.role' => ['nullable', 'string', 'regex:'.($adapter instanceof Discord
                ? '/\A[^\p{Cc}]{1,100}\z/u' : $adapter->rolePattern())],
            'bindings.*.squad' => ['nullable', 'required_with:bindings.*.role', 'integer', 'min:0'],
        ];
        if (!$server->exists) {
            $rules['target'] = ['required', 'string', 'regex:'.$adapter->targetPattern(),
                Rule::unique('connector_servers')->where('driver', $server->driver)];
        }
        foreach ($fields as $key) {
            $rules[$key] = $key === 'address'
                ? ['required', 'string', 'max:200', 'regex:/^[a-zA-Z0-9.-]+(:[0-9]{1,5})?$/D']
                : 'required|string|max:128';
        }
        if ($adapter::INVITE) {
            $fields[] = 'invite';
            $rules['invite'] = ['nullable', 'string', 'max:1000', 'url:https'];
        }
        foreach ($adapter::SECRETS as $key) {
            $rules[$key] = [isset($credentials[$key]) ? 'nullable' : 'required', 'string', 'max:2048'];
        }

        $labels = [
            'target' => 'target_'.$server->driver,
            'token' => 'token_'.$server->driver,
            'bindings.*' => 'bindings',
            'bindings.*.role' => 'role',
            'bindings.*.auto' => 'auto_role',
            'bindings.*.create' => 'discord_create',
            'bindings.*.squad' => 'squad',
        ];
        $attributes = [];
        foreach (array_keys($rules) as $key) {
            $attributes[$key] = in_array($key, ['mode', 'minutes', 'until', 'notify', 'unlinked', 'auto_unlinked', 'all_roles'], true)
                ? __('connectors::migration.'.$key) : __('connectors::ui.'.($labels[$key] ?? $key));
        }
        $messages = array_fill_keys(['array', 'boolean', 'integer', 'min', 'regex', 'string', 'url'],
            __('connectors::ui.invalid_field'));
        $validator = Validator::make($request->all(), $rules, $messages + [
            'in' => __('connectors::ui.invalid_field'),
            'date_format' => __('connectors::ui.invalid_field'),
            'between' => __('connectors::ui.invalid_field'),
            'required' => __('connectors::ui.required_field'),
            'prohibited' => __('connectors::ui.invalid_field'),
            'required_with' => __('connectors::ui.required_field'),
            'bindings.max' => __('connectors::ui.max_bindings'),
            'max' => __('connectors::ui.max_length'),
            'unique' => __('connectors::ui.duplicate_target'),
        ], $attributes);
        $validator->after(function ($validator) use ($request, $adapter, $server) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            if ($request->input('mode') === 'grant' && $request->filled('until')
                && strtotime($request->input('until').' UTC') <= now()->timestamp) {
                $validator->errors()->add('until', __('connectors::migration.future'));
            }
            $rows = collect($request->input('bindings'));
            foreach ($rows as $row) {
                if (!empty($row['create']) && ($request->input('mode', $server->mode()) === 'preview' || !empty($row['auto']) || (int) ($row['squad'] ?? 0) < 1
                    || blank($row['role'] ?? null) || preg_match($adapter->rolePattern(), trim($row['role']))
                    || !$request->boolean('enabled'))) {
                    $validator->errors()->add('bindings', __('connectors::ui.discord_create_invalid'));
                    return;
                }
                if (!empty($row['auto']) && ((int) ($row['squad'] ?? 0) < 1 || filled($row['role'] ?? null))) {
                    $validator->errors()->add('bindings', __('connectors::ui.auto_invalid'));
                    return;
                }
            }
            $ids = $rows->filter(fn ($row) => !empty($row['auto']) || filled($row['role'] ?? null))->pluck('squad')
                ->map(fn ($id) => (int) $id)->filter()->unique();
            if (Squad::withoutGlobalScopes()->whereKey($ids->all())->count() !== $ids->count()) {
                $validator->errors()->add('bindings', __('connectors::ui.unknown_squad'));
            }
        });
        if ($validator->fails()) {
            // Never flash submitted credentials into a session.
            return back()->withErrors($validator)->withInput($request->except($adapter::SECRETS));
        }
        $data = $validator->validated();
        foreach ($fields as $key) {
            $credentials[$key] = $data[$key] ?? null;
        }
        foreach ($adapter::SECRETS as $key) {
            if ($request->filled($key)) {
                $credentials[$key] = $data[$key];
            }
        }
        $rows = $data['bindings'] ?? [];
        if ($adapter instanceof Discord) {
            // A new guild or rotated token must be used for this lookup.
            $connection = clone $server;
            $connection->target = $server->exists ? $server->target : $data['target'];
            $connection->credentials = $credentials;
            try {
                $rows = $adapter->resolveBindings($connection, $rows);
            } catch (ValidationException $e) {
                return back()->withErrors($e->errors())->withInput($request->except($adapter::SECRETS));
            } catch (\Throwable $e) {
                return back()->withErrors(['bindings' => __('connectors::ui.discord_lookup_failed')])
                    ->withInput($request->except($adapter::SECRETS));
            }
        }
        $bindings = collect($rows)
            ->filter(fn ($row) => !empty($row['auto']) || filled($row['role'] ?? null))
            ->map(fn ($row) => !empty($row['auto'])
                ? ['squad' => (int) $row['squad'], 'auto' => true]
                : ['squad' => (int) $row['squad'], 'role' => $row['role']] + array_intersect_key($row, ['label' => true]))
            ->unique(fn ($row) => $row['squad'].'/'.($row['role'] ?? ':auto'))->values()->all();
        if (!$server->exists) {
            $server->target = $data['target'];
        }
        if (isset($data['mode'])) {
            $policy = [
                'mode' => $data['mode'], 'minutes' => (int) $data['minutes'],
                'since' => $server->mode() === $data['mode'] ? ($server->policy['since'] ?? 0) : now()->timestamp,
                'until' => $data['mode'] === 'grant' && !empty($data['until']) ? strtotime($data['until'].' UTC') : null,
                'notify' => $request->boolean('notify'), 'unlinked' => $request->boolean('unlinked'),
                'auto_unlinked' => $adapter instanceof Discord && $request->boolean('auto_unlinked'),
                'all_roles' => $adapter instanceof Discord && $request->boolean('auto_unlinked') && $request->boolean('all_roles'),
            ];
            $server->policy = $policy;
        }
        $server->fill([
            'name' => $data['name'], 'description' => $data['description'] ?? null,
            'sync_names' => $request->boolean('sync_names', (bool) $server->sync_names),
            'enabled' => $request->boolean('enabled'), 'credentials' => $credentials, 'bindings' => $bindings,
        ])->save();
        if (isset($policy) && !$policy['unlinked']) {
            $server->cleanups()->where('automatic', false)->delete();
        }
        if ($server->driver === 'discord') {
            $automatic = $server->cleanups()->where('automatic', true);
            if (!$server->automaticCleanup() || !$server->enabled || $server->mode() !== 'normal') {
                $automatic->delete();
            } elseif (!$server->allDiscordRoles()) {
                $automatic->whereNotIn('role', $server->boundRoles())->delete();
            }
        }
        return redirect()->route('connectors.edit', $server)->with('success', __('connectors::ui.saved'));
    }

    public function destroy(Server $server)
    {
        return DB::transaction(function () use ($server) {
            $server = Server::lockForUpdate()->findOrFail($server->id);
            if ($server->enabled || $server->links()->exists()) {
                return back()->with('error', __('connectors::ui.drain'));
            }
            foreach (Permission::whereIn('title', [
                "communications.view_{$server->id}", "communications.join_{$server->id}",
            ])->get() as $permission) {
                $permission->roles()->detach();
                $permission->delete();
            }
            $server->delete();
            return redirect()->route('connectors.settings')->with('success', __('connectors::ui.saved'));
        });
    }
}
