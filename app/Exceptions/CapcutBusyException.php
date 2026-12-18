<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * CapCut's gateway did not answer in time (HTTP 502/503/504): the request may still have gone through.
 */
class CapcutBusyException extends RuntimeException {}
