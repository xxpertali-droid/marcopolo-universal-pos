<?php

namespace App\Models;

/**
 * A cash-in / cash-out movement during a shift.
 *
 * Stored on the existing `cash_register_entries` table (historical name kept).
 * `CashMovement` is the domain name for the same record.
 */
class CashMovement extends CashRegisterEntry
{
    protected $table = 'cash_register_entries';
}
