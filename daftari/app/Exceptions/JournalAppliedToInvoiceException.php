<?php

namespace App\Exceptions;

/**
 * Thrown when a journal entry is reversed or rebuilt while an invoice has been settled
 * against one of its lines ("Apply customer balance"). A kind of PeriodLockedException so
 * every caller that already handles a closed period — and the global handler in
 * bootstrap/app.php — shows it as an ordinary form error instead of a 500.
 */
class JournalAppliedToInvoiceException extends PeriodLockedException {}
