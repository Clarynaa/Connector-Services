<?php

use SeatPlugins\ConnectorServices\Drivers\Mumble;
use SeatPlugins\ConnectorServices\Mumble\{Buffer, IceConnection};
use SeatPlugins\ConnectorServices\MumbleCheckCommand;
use Symfony\Component\Console\Tester\CommandTester;

$originalConfig = config('connector-services');
config(['connector-services.mumble_driver' => 'auto', 'connector-services.ice_proxy' => 'Meta:tcp -h voice.example -p 6502']);
$adapter = new Mumble();
check($adapter->transport() === 'php', 'simple private TCP uses PHP without a Python executable or Slice file');
config(['connector-services.ice_proxy' => 'Meta:ssl -h voice.example -p 6502']);
check($adapter->transport() === 'python', 'complex Ice proxies retain the original transport');
config(['connector-services.mumble_driver' => 'python', 'connector-services.ice_proxy' => 'Meta:tcp -h 127.0.0.1 -p 6502']);
check($adapter->transport() === 'python', 'explicit Python opt-in preserved');
check(!IceConnection::supports('Meta:tcp -h 127.0.0.1 -p 0')
    && !IceConnection::supports('Meta:tcp -h example.org -p 65536')
    && !IceConnection::supports('Meta:tcp -h example.org -p 6502:tcp -h other.example -p 6502'),
    'invalid endpoints never reach native TCP');

foreach ([0, 254, 255, 256, 65536] as $length) {
    $value = str_repeat('x', $length);
    $in = new Buffer(Buffer::text($value));
    check($value === $in->string(), "Ice variable-length field ($length bytes)");
    $in->finish();
}
foreach (["\x01", "\xff\x00", "\xff\xff\xff\xff\xff", "\x00\x01"] as $idx => $bytes) {
    $rejected = false;
    try {
        $in = new Buffer($bytes);
        $in->string();
        $in->finish();
    } catch (RuntimeException $e) {
        $rejected = true;
    }
    check($rejected, "invalid or incomplete Ice field rejected ($idx)");
}
config(['connector-services.mumble_driver' => 'php', 'connector-services.ice_proxy' => 'invalid']);
$probe = new MumbleCheckCommand();
$probe->setLaravel(app());
$tester = new CommandTester($probe);
check($tester->execute(['--server' => 'x']) === 2, 'Mumble check rejects invalid connector IDs');
check($tester->execute(['--server' => (string) $voice->id]) === 1
    && str_contains($tester->getDisplay(), '(php)') && !str_contains($tester->getDisplay(), 'ice-test'),
    'failed read-only Mumble check reports driver without credentials');
config(['connector-services' => $originalConfig]);
