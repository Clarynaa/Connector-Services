<?php

// Only exercised by the disposable Ice server in mumble.py.
use SeatPlugins\ConnectorServices\Mumble\{IceConnection, NativeClient};

if (PHP_SAPI !== 'cli') {
    exit(1);
}
require getenv('TEST_AUTOLOAD') ?: __DIR__.'/../vendor/autoload.php';
$input = json_decode(stream_get_contents(STDIN), true, 32, JSON_THROW_ON_ERROR);
$ice = new IceConnection($input['proxy'], $input['token'], $input['server']);
echo json_encode((new NativeClient($ice))->request($input), JSON_THROW_ON_ERROR);
