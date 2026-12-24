<?php

namespace App\Exceptions;

/**
 * Thrown when an entry is reversed or rebuilt while one of its lines is matched
 * to a COMPLETED bank reconciliation. It is a kind of PeriodLockedException so
 * every caller that already handles a closed period — and the global handler
 * in bootstrap/app.php — shows it as an ordinary form error instead of a 500.
 */
class ReconciliationLockedException extends PeriodLockedException {}
