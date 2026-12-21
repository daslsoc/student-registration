<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised when the year-end backup (SQL dump or CSV export) cannot be written.
 */
class YearEndBackupException extends RuntimeException {}
