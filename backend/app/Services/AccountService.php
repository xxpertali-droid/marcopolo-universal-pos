<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Double-entry posting helpers. System accounts are created lazily so the
 * module works in both seeded dev DBs and RefreshDatabase test suites.
 */
class AccountService
{
    /** code => [name, type] */
    public const SYSTEM_ACCOUNTS = [
        'CASH' => ['Cash', 'asset'],
        'BANK' => ['Bank', 'asset'],
        'AR' => ['Accounts Receivable', 'asset'],
        'INVENTORY' => ['Inventory', 'asset'],
        'AP' => ['Accounts Payable', 'liability'],
        'EQUITY' => ["Owner's Equity", 'equity'],
        'SALES' => ['Sales Income', 'income'],
        'EXPENSE' => ['Expenses', 'expense'],
        'COMMISSION_EXPENSE' => ['Commission Expense', 'expense'],
        'COMMISSION_PAYABLE' => ['Commission Payable', 'liability'],
    ];

    public static function ensureSystemAccounts(): void
    {
        // One read for the whole chart instead of one per code (firstOrCreate
        // ran 10 SELECTs + 10 INSERTs on a fresh install, and every call to
        // account() re-ran them). Only the genuinely missing codes are inserted.
        $existing = Account::whereIn('code', array_keys(self::SYSTEM_ACCOUNTS))
            ->pluck('code')
            ->flip();

        foreach (self::SYSTEM_ACCOUNTS as $code => [$name, $type]) {
            if ($existing->has($code)) {
                continue;
            }
            Account::create([
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'opening_balance' => 0,
                'is_system' => true,
                'is_active' => true,
            ]);
        }
    }

    public static function account(string $code): Account
    {
        // Fast path: the account already exists (the normal case once the chart
        // is seeded) — return it without re-checking all ten system accounts.
        $account = Account::where('code', $code)->first();
        if ($account) {
            return $account;
        }

        self::ensureSystemAccounts();

        return Account::where('code', $code)->firstOrFail();
    }

    /**
     * Post a single entry (debit or credit) to an account.
     */
    public static function post(
        string $code,
        string $type,
        float $amount,
        ?string $date = null,
        ?string $description = null,
        ?string $reference = null,
        ?int $userId = null,
        ?int $transferId = null,
    ): AccountTransaction {
        if (! in_array($type, ['debit', 'credit'], true)) {
            throw new \InvalidArgumentException('Transaction type must be debit or credit.');
        }

        return AccountTransaction::create([
            'account_id' => self::account($code)->id,
            'date' => $date ?? now()->toDateString(),
            'type' => $type,
            'amount' => round($amount, 2),
            'description' => $description,
            'reference' => $reference,
            'transfer_id' => $transferId,
            'user_id' => $userId,
        ]);
    }

    /**
     * Transfer between two accounts: debit one, credit the other (balanced).
     */
    public static function transfer(
        string $fromCode,
        string $toCode,
        float $amount,
        ?string $date = null,
        ?string $description = null,
        ?int $userId = null,
    ): array {
        $transferId = random_int(1000000000, 9999999999);

        return DB::transaction(function () use ($fromCode, $toCode, $amount, $date, $description, $userId, $transferId) {
            $from = self::account($fromCode);
            $to = self::account($toCode);
            if ($from->id === $to->id) {
                throw new \InvalidArgumentException('Cannot transfer between the same account.');
            }

            self::post($fromCode, 'credit', $amount, $date, $description, 'TRF-'.$transferId, $userId, $transferId);
            self::post($toCode, 'debit', $amount, $date, $description, 'TRF-'.$transferId, $userId, $transferId);

            return ['transfer_id' => $transferId];
        });
    }
}
