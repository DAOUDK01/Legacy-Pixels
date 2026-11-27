<?php

namespace App\Domain\Media\Exceptions;

/** Storage outage, throttling that outlived the retry budget, exhausted quota or missing configuration. */
class StorageUnavailable extends DependencyUnavailable {}
