<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class PaymentReceived
{
    use Dispatchable;

    public function __construct(
        public string $payableType,
        public object $entity,
        public float $amount,
        public ?User $user
    ) {}
}
