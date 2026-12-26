<?php

namespace App\Exceptions;

use RuntimeException;

/** Thrown when "block overselling" is on and a sale would take stock below what is available. */
class InsufficientStockException extends RuntimeException
{
    public function render($request)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $this->getMessage()], 422);
        }

        return back()->withInput()->with('error', $this->getMessage());
    }
}
