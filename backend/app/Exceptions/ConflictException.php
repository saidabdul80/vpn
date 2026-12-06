<?php

namespace App\Exceptions;

use RuntimeException;

/** A request that is valid but not allowed in the subject's current state (HTTP 409). */
class ConflictException extends RuntimeException {}
