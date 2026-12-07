<?php

namespace App\Events;

use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class SaleCompleted
{
    use Dispatchable;

    public function __construct(public PosOrder $order, public ?User $user) {}
}
