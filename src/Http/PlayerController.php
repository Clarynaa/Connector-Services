<?php

namespace SeatPlugins\ConnectorServices\Http;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Cache, Log, RateLimiter};
use Illuminate\Support\Str;
use SeatPlugins\ConnectorServices\Drivers\{Mumble, OAuth};
use SeatPlugins\ConnectorServices\{Cleanup, Link, Server, Synchronizer};
use Throwable;

class PlayerController
{
    public function index(Request $request)
    {
        $servers = Server::where('enabled', true)->orderBy('id')
            ->with(['links' => fn ($query) => $query->where('user_id', $request->user()->id)])
            ->get()->filter(fn (Server $server) => $server->visible($request->user()));
        return view('connectors::index', compact('servers'));
    }

    public function info(Request $request, Server $server)
    {
        abort_unless($server->visible($request->user()), 404);
        $link = $server->links()->where('user_id', $request->user()->id)->first();
        $canJoin = $server->joinable($request->user());
        return response()->view('connectors::info', compact('server', 'link', 'canJoin'))
            ->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function authorizeJoin(Request $request, Server $server): void
    {
        abort_unless($server->joinable($request->user()) && $server->mode() !== 'preview', 403);
        abort_if($server->links()->where('user_id', $request->user()->id)->exists(), 409);
    }

    public function join(Request $request, Server $server)
    {
        $this->authorizeJoin($request, $server);
        $driver = $server->adapter();
        $challenge = ['user' => $request->user()->id, 'expires' => time() + 600];

        if ($driver instanceof OAuth) {
            $state = Str::random(64);
            $request->session()->put("connectors.{$server->id}", $challenge + ['state' => $state]);
            return redirect()->away($driver->authorize($server, $state));
        }

        if ($server->driver === 'qq') {
            $id = $request->validate([
                'qq' => ['required', 'string', 'regex:'.$driver->targetPattern()],
            ], [
                'required' => __('connectors::ui.required_field'),
                'string' => __('connectors::ui.invalid_field'),
                'regex' => __('connectors::ui.invalid_field'),
            ], ['qq' => __('connectors::ui.qq_number')])['qq'];
            $key = 'connectors:otp:'.$id;
            abort_if(RateLimiter::tooManyAttempts($key, 3), 429);
            RateLimiter::hit($key, 600);
            $code = (string) random_int(10000000, 99999999);
            try {
                $driver->challenge($server, $id, $code);
            } catch (Throwable $e) {
                return $this->failure($server, $e);
            }
            $request->session()->put("connectors.{$server->id}", $challenge + [
                'id' => $id, 'hash' => hash('sha256', $code),
            ]);
            return redirect()->route('connectors.info', $server);
        }

        abort_unless($driver instanceof Mumble, 404);
        $name = 'seat-'.$request->user()->id.'-'.bin2hex(random_bytes(6));
        return $this->connect($request, $server, $name, Str::random(32));
    }

    private function challenge(Request $request, Server $server): array
    {
        $this->authorizeJoin($request, $server);
        $data = $request->session()->pull("connectors.{$server->id}");
        abort_unless($data && $data['user'] === $request->user()->id && $data['expires'] >= time(), 403);
        return $data;
    }

    public function callback(Request $request, Server $server)
    {
        $driver = $server->adapter();
        abort_unless($driver instanceof OAuth, 404);
        $data = $this->challenge($request, $server);
        abort_unless(is_string($request->state) && hash_equals($data['state'], $request->state), 403);
        if (!is_string($request->code) || empty($request->code)) {
            return redirect()->route('connectors.index')->with('error', __('connectors::ui.cancelled'));
        }

        try {
            [$id, $secret] = $driver->identify($server, $request->code);
        } catch (Throwable $e) {
            return $this->failure($server, $e);
        }
        return $this->connect($request, $server, $id, $secret);
    }

    public function verify(Request $request, Server $server)
    {
        abort_unless($server->driver === 'qq', 404);
        $data = $this->challenge($request, $server);
        if (!is_string($request->otp) || !hash_equals($data['hash'], hash('sha256', $request->otp))) {
            return redirect()->route('connectors.info', $server)->with('error', __('connectors::ui.invalid_code'));
        }
        return $this->connect($request, $server, $data['id'], null);
    }

    private function connect(Request $request, Server $server, string $id, ?string $secret)
    {
        $create = function () use ($request, $server, $id, $secret) {
            $link = $server->links()->create([
                'user_id' => $request->user()->id, 'remote_id' => $id, 'secret' => $secret, 'managed' => [],
            ]);
            if ($server->driver === 'discord' || !empty($server->policy['unlinked'])) {
                $server->cleanups()->where($server->driver === 'mumble' ? 'name' : 'member', $id)->delete();
            }
            return $link;
        };
        try {
            $link = $server->driver === 'discord'
                ? Cache::lock(Cleanup::memberLock($server, $id), 90)->block(10, $create)
                : $create();
        } catch (UniqueConstraintViolationException $e) {
            return redirect()->route('connectors.index')->with('error', __('connectors::ui.duplicate'));
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            return $this->failure($server, $e);
        }
        return $this->reconcile($server, $link);
    }

    private function failure(Server $server, Throwable $e)
    {
        Log::warning('Connector identification failed', ['server' => $server->id, 'type' => get_class($e)]);
        return redirect()->route('connectors.info', $server)->with('error', __('connectors::ui.verify_failed'));
    }

    public function reset(Request $request, Server $server)
    {
        abort_unless($server->visible($request->user()), 404);
        abort_unless($server->mode() === 'normal', 403);
        $link = $server->links()->where('user_id', $request->user()->id)->firstOrFail();
        return $this->reconcile($server, $link, true);
    }

    public function sync(Request $request, Server $server)
    {
        abort_unless($server->joinable($request->user()) && $server->mode() !== 'preview', 403);
        $link = $server->links()->where('user_id', $request->user()->id)->firstOrFail();
        return $this->reconcile($server, $link);
    }

    private function reconcile(Server $server, Link $link, bool $reset = false)
    {
        $ok = app(Synchronizer::class)->run($link, $reset);
        $response = $reset || !Link::whereKey($link->id)->exists()
            ? redirect()->route('connectors.index')
            : redirect()->route('connectors.info', $server);
        return $ok ? $response->with('success', __('connectors::ui.saved'))
            : $response->with('warning', __('connectors::ui.retry'));
    }
}
