<?php

namespace App\Events;

use App\Models\CashRegister;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class CashRegisterChanged
{
    use Dispatchable;

    public function __construct(public CashRegister $register, public string $action, public ?User $user) {}
}
