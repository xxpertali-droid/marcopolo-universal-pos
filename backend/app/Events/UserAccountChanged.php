<?php

namespace App\Events;

use App\Models\User;
use Illuminate\Foundation\Events\Dispatchable;

class UserAccountChanged
{
    use Dispatchable;

    public function __construct(public User $target, public string $action, public ?User $actor) {}
}
