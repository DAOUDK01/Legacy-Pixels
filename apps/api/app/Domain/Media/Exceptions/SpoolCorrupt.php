<?php

namespace App\Domain\Media\Exceptions;

use RuntimeException;

/** Spooled bytes are missing, truncated or do not match the acknowledged upload. The file must be uploaded again. */
class SpoolCorrupt extends RuntimeException {}
