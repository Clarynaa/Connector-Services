<?php

namespace SeatPlugins\ConnectorServices\Mumble;

use RuntimeException;

/**
 * Synchronous, uncompressed Ice 1.0 requests for one Mumble operation.
 * A reply can supply an object identity, never a new network destination.
 */
final class IceConnection
{
    private const MAGIC = "IceP\x01\x00\x01\x00";
    private const MAX_FRAME = 8 * 1024 * 1024;
    private const PROXY = '/^Meta:tcp\s+-h\s+([A-Za-z0-9_.-]+)\s+-p\s+([0-9]{1,5})$/D';
    private $socket;
    private int $sequence = 0;
    private string $identity;
    private float $deadline;

    public static function supports(string $proxy): bool
    {
        return preg_match(self::PROXY, trim($proxy), $parts) && (int) $parts[2] > 0 && (int) $parts[2] <= 65535;
    }

    public function __construct(string $proxy, private readonly string $secret, int $server)
    {
        if (!self::supports($proxy) || $secret === '' || $server < 1) {
            throw new RuntimeException('Invalid Mumble connection settings');
        }
        preg_match(self::PROXY, trim($proxy), $parts);
        $this->deadline = microtime(true) + 25;
        $this->socket = @stream_socket_client("tcp://{$parts[1]}:{$parts[2]}", $errno, $error, 4);
        if (!$this->socket) {
            throw new RuntimeException('Mumble Ice connection failed');
        }
        if ($this->frame(3) !== '') {
            throw new RuntimeException('Invalid Ice handshake');
        }
        $this->identity = Buffer::text('Meta')."\0";
        $reply = $this->call('getServer', pack('V', $server));
        $name = $reply->string();
        $category = $reply->string();
        if ($name === '') {
            throw new RuntimeException('Missing Mumble virtual server');
        }
        $this->identity = Buffer::text($name).Buffer::text($category);
    }

    public function __destruct()
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
    }

    private function timeout(): void
    {
        $remaining = min(8.0, $this->deadline - microtime(true));
        if ($remaining < 0.001) {
            throw new RuntimeException('Ice operation timed out');
        }
        stream_set_timeout($this->socket, (int) $remaining, (int) (($remaining - (int) $remaining) * 1e6));
    }

    private function read(int $length): string
    {
        $bytes = '';
        while (strlen($bytes) < $length) {
            $this->timeout();
            $part = @fread($this->socket, $length - strlen($bytes));
            if ($part === false || $part === '') {
                throw new RuntimeException('Ice read failed');
            }
            $bytes .= $part;
        }
        return $bytes;
    }

    private function frame(int $type): string
    {
        $head = $this->read(14);
        $length = unpack('V', substr($head, 10))[1];
        if (substr($head, 0, 10) !== self::MAGIC.chr($type)."\0" || $length < 14 || $length > self::MAX_FRAME) {
            throw new RuntimeException('Invalid Ice message');
        }
        return $this->read($length - 14);
    }

    public function call(string $method, string $args = '', bool $idempotent = true): Buffer
    {
        $id = ++$this->sequence;
        $body = pack('V', $id).$this->identity."\0".Buffer::text($method).chr($idempotent ? 2 : 0)
            ."\x01".Buffer::text('secret').Buffer::text($this->secret)
            .pack('V', 6 + strlen($args))."\x01\x00".$args;
        $out = self::MAGIC."\0\0".pack('V', 14 + strlen($body)).$body;
        while ($out !== '') {
            $this->timeout();
            $n = @fwrite($this->socket, $out);
            if (!$n) {
                throw new RuntimeException('Ice write failed');
            }
            $out = substr($out, $n);
        }

        $frame = $this->frame(2);
        $reply = new Buffer($frame);
        if ($reply->int() !== $id) {
            throw new RuntimeException('Unexpected Ice request ID');
        }
        $status = ord($reply->take(1));
        if ($status > 1 || $reply->int() !== strlen($frame) - 5 || $reply->take(2) !== "\x01\x00") {
            throw new RuntimeException('Ice request rejected');
        }
        if ($status === 1) {
            $reply->take(1); // Ice 1.0 uses-classes flag
            $type = $reply->string();
            if (in_array($type, ['::MumbleServer::InvalidUserException', '::Murmur::InvalidUserException'], true)) {
                throw new InvalidUser();
            }
            throw new RuntimeException('Mumble rejected the operation');
        }
        return new Buffer($reply->take(strlen($frame) - 11));
    }
}
