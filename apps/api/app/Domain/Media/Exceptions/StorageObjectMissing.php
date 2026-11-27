<?php

namespace App\Domain\Media\Exceptions;

use RuntimeException;

/** The stored object no longer exists at the provider (for example it was deleted outside the portal). */
class StorageObjectMissing extends RuntimeException {}
