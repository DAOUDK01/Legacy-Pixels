<?php

namespace App\Domain\Media;

/** In-memory byte source for small server-generated assets and tests. */
final class StringSource implements ByteSource
{
    public function __construct(private readonly string $bytes) {}

    public function size(): int
    {
        return strlen($this->bytes);
    }

    public function read(int $offset, int $length): string
    {
        return $length <= 0 || $offset >= strlen($this->bytes) ? '' : substr($this->bytes, $offset, $length);
    }

    public function stream(int $offset = 0, ?int $length = null, int $blockBytes = 1048576): iterable
    {
        $end = $length === null ? strlen($this->bytes) : min(strlen($this->bytes), $offset + $length);
        for ($at = $offset; $at < $end; $at += $blockBytes) {
            yield substr($this->bytes, $at, min($blockBytes, $end - $at));
        }
    }
}
