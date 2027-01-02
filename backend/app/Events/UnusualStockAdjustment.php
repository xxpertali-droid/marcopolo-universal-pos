<?php

namespace App\Events;

use App\Models\Product;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A manual stock adjustment moved an unusually large amount of stock (or wiped
 * the product out). Handled by NotificationSubscriber → admin alert.
 */
class UnusualStockAdjustment
{
    use Dispatchable;

    public function __construct(
        public Product $product,
        public float $before,
        public float $after,
        public float $change,
        public string $type,
        public ?string $reason = null,
        public ?int $userId = null,
    ) {}
}
