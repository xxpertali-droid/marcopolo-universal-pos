<?php

namespace App\Events;

use App\Models\Purchase;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class PurchaseReceived
{
    use Dispatchable;

    public function __construct(public Purchase $purchase, public ?User $user) {}
}
