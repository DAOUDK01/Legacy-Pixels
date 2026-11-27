<?php

namespace App\Domain\Media\Exceptions;

use RuntimeException;

/**
 * A dependency of the media pipeline (storage provider, malware scanner) is temporarily unusable.
 * The asset stays pending in the encrypted spool and the work is retried with backoff
 * (specification sections 18 and 29); it is never reported as available while bytes are missing.
 */
class DependencyUnavailable extends RuntimeException {}
