<?php

namespace SeatPlugins\ConnectorServices\Mumble;

use RuntimeException;

/** Bounds-checked primitives for the Ice 1.0 encoding used by Mumble. */
final class Buffer
{
    private int $offset = 0;

    public function __construct(private readonly string $data) {}

    public static function size(int $n): string
    {
        return $n < 255 ? chr($n) : "\xff".pack('V', $n);
    }

    public static function text(string $s): string
    {
        return self::size(strlen($s)).$s;
    }

    public function take(int $n): string
    {
        if ($n < 0 || $n > strlen($this->data) - $this->offset) {
            throw new RuntimeException('Truncated Ice reply');
        }
        $start = $this->offset;
        $this->offset += $n;
        return substr($this->data, $start, $n);
    }

    public function int(): int
    {
        $n = unpack('V', $this->take(4))[1];
        return $n > 0x7fffffff ? $n - 0x100000000 : $n;
    }

    public function length(): int
    {
        $n = ord($this->take(1));
        $n = $n === 255 ? $this->int() : $n;
        if ($n < 0 || $n > strlen($this->data) - $this->offset) {
            throw new RuntimeException('Invalid Ice length');
        }
        return $n;
    }

    public function string(): string
    {
        return $this->take($this->length());
    }

    public function position(): int
    {
        return $this->offset;
    }

    public function since(int $start): string
    {
        return substr($this->data, $start, $this->offset - $start);
    }

    public function finish(): void
    {
        if ($this->offset !== strlen($this->data)) {
            throw new RuntimeException('Unexpected Ice reply layout');
        }
    }
}
