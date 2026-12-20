<?php

return [
    // Only the installation operator can select network destinations.
    'onebot' => env('CONNECTORS_ONEBOT_URL'),
    'mumble_driver' => env('CONNECTORS_MUMBLE_DRIVER', 'auto'),
    'python' => env('CONNECTORS_PYTHON', 'python3'),
    'ice_slice' => env('CONNECTORS_ICE_SLICE', '/usr/share/mumble-server/Murmur.ice'),
    'ice_proxy' => env('CONNECTORS_ICE_PROXY', 'Meta:tcp -h 127.0.0.1 -p 6502'),
];
