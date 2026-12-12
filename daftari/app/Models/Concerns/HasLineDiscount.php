<?php

namespace App\Models\Concerns;

/**
 * For document line models that store list_price / discount_type /
 * discount_value next to the net unit_price.
 */
trait HasLineDiscount
{
    public function hasLineDiscount(): bool
    {
        return (float) $this->list_price > 0 && $this->discountPerUnit() > 0.004;
    }

    public function discountPerUnit(): float
    {
        return round((float) $this->list_price - (float) $this->unit_price, 2);
    }

    public function discountPercent(): float
    {
        return (float) $this->list_price > 0 ? round($this->discountPerUnit() / (float) $this->list_price * 100, 2) : 0.0;
    }

    public function lineDiscountTotal(): float
    {
        return $this->hasLineDiscount() ? round($this->discountPerUnit() * (float) $this->quantity, 2) : 0.0;
    }
}
