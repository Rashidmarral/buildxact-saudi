<?php

namespace App\Exceptions;

use RuntimeException;

/** A merge/retire/reactivate request that breaks an accounting rule; the message is user-facing. */
class AccountRetirementException extends RuntimeException {}
