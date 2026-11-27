<?php

namespace App\Domain\Media;

use App\Domain\Media\Exceptions\SpoolCorrupt;

/**
 * Decrypting, random-access view over the spooled chunks of one upload. Chunk boundaries are verified
 * against the acknowledged size while reading, so a missing, truncated or stale chunk is detected
 * instead of silently corrupting the stored file.
 */
final class SpoolSource implements ByteSource
{
    /** @var list<int> */
    private array $starts;

    private ?int $cachedStart = null;

    private string $cached = '';

    public function __construct(private readonly string $uploadId, private readonly int $size)
    {
        // Chunks at or beyond the acknowledged size were never committed (an interrupted write) and are ignored.
        $this->starts = array_values(array_filter(Spool::partStarts($uploadId), fn (int $start) => $start < $size));
        if ($size > 0 && ($this->starts === [] || $this->starts[0] !== 0)) {
            throw new SpoolCorrupt('The uploaded bytes are no longer in the spool.');
        }
    }

    public function size(): int
    {
        return $this->size;
    }

    public function read(int $offset, int $length): string
    {
        $out = '';
        $end = min($this->size, $offset + max(0, $length));
        while ($offset < $end) {
            $index = $this->indexFor($offset);
            $part = $this->part($index);
            $piece = substr($part, $offset - $this->starts[$index], $end - $offset);
            if ($piece === '') {
                throw new SpoolCorrupt('A spooled chunk is shorter than acknowledged.');
            }
            $out .= $piece;
            $offset += strlen($piece);
        }

        return $out;
    }

    public function stream(int $offset = 0, ?int $length = null, int $blockBytes = 1048576): iterable
    {
        $end = $length === null ? $this->size : min($this->size, $offset + $length);
        while ($offset < $end) {
            $block = $this->read($offset, min($blockBytes, $end - $offset));
            $offset += strlen($block);
            yield $block;
        }
    }

    private function indexFor(int $offset): int
    {
        $low = 0;
        $high = count($this->starts) - 1;
        while ($low < $high) {
            $mid = intdiv($low + $high + 1, 2);
            if ($this->starts[$mid] <= $offset) {
                $low = $mid;
            } else {
                $high = $mid - 1;
            }
        }

        return $low;
    }

    private function part(int $index): string
    {
        $start = $this->starts[$index];
        if ($this->cachedStart !== $start) {
            $expected = ($this->starts[$index + 1] ?? $this->size) - $start;
            try {
                $plain = Spool::readPart($this->uploadId, $start);
            } catch (SpoolCorrupt $e) {
                throw $e;
            } catch (\Throwable) {
                throw new SpoolCorrupt('A spooled chunk could not be read.');
            }
            if (strlen($plain) !== $expected) {
                throw new SpoolCorrupt('A spooled chunk does not match the acknowledged byte range.');
            }
            $this->cached = $plain;
            $this->cachedStart = $start;
        }

        return $this->cached;
    }
}
