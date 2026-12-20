<?php

namespace SeatPlugins\ConnectorServices\Drivers;

use SeatPlugins\ConnectorServices\Server;

abstract class OAuth extends Driver
{
    public const FIELDS = ['client_id'];
    public const SECRETS = ['client_secret', 'token'];

    public function authorize(Server $server, string $state): string
    {
        $query = [
            'client_id' => $server->credentials['client_id'],
            'redirect_uri' => route('connectors.callback', $server),
            'response_type' => 'code',
            'state' => $state,
            'scope' => static::SCOPE,
        ];
        if ($server->driver === 'slack') {
            $query['team'] = $server->target;
        }
        return static::AUTHORIZE.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    protected function exchange(Server $server, string $code): string
    {
        $data = $this->json($this->http()->asForm()->post(static::TOKEN, [
            'client_id' => $server->credentials['client_id'],
            'client_secret' => $server->credentials['client_secret'],
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => route('connectors.callback', $server),
        ]));
        $this->check(!empty($data['access_token']));
        return $data['access_token'];
    }

    abstract public function identify(Server $server, string $code): array;
}
