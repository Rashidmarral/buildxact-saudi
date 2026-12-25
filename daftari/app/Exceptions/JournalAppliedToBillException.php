<?php

namespace App\Exceptions;

/**
 * Thrown when a journal entry is reversed or rebuilt while a bill has been
 * settled against one of its lines ("Apply supplier balance"). It is a kind of
 * PeriodLockedException so every caller that already handles a closed period —
 * and the global handler in bootstrap/app.php — shows it as an ordinary form
 * error instead of a 500.
 */
class JournalAppliedToBillException extends PeriodLockedException {}
