<?php

namespace App\Domain\Media\Exceptions;

use RuntimeException;

/** A transfer attempt failed for a reason retrying the same request cannot fix (rejected or unverifiable result). */
class TransferFailed extends RuntimeException {}
