<?php

namespace App\Models;

/**
 * A cashier's SHIFT on a physical register.
 *
 * The shift is stored on the existing `cash_registers` table (historical name
 * kept because renaming it would break the controller, routes and frontend).
 * This subclass gives the domain a precise name without renaming anything:
 * `CashRegister` == the shift, and `CashRegisterSession` is the same record.
 */
class CashRegisterSession extends CashRegister
{
    protected $table = 'cash_registers';
}
