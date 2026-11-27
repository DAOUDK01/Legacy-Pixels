<?php

namespace App\Domain\Media;

/** Random-access plaintext bytes of one logical asset (the decrypted upload spool, or any other source). */
interface ByteSource
{
    public function size(): int;

    /** Exactly $length bytes starting at $offset (fewer only at the end of the source). */
    public function read(int $offset, int $length): string;

    /** @return iterable<string> consecutive blocks from $offset, at most $length bytes in total */
    public function stream(int $offset = 0, ?int $length = null, int $blockBytes = 1048576): iterable;
}
