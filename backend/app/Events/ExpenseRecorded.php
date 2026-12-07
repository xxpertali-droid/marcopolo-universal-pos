<?php

namespace App\Events;

use App\Models\Expense;
use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class ExpenseRecorded
{
    use Dispatchable;

    public function __construct(public Expense $expense, public ?User $user) {}
}
