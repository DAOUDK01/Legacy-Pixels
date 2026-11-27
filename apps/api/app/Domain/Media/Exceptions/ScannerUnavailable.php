<?php

namespace App\Domain\Media\Exceptions;

/** The malware scanner could not give a verdict. Unscanned bytes are never transferred (fail closed). */
class ScannerUnavailable extends DependencyUnavailable {}
