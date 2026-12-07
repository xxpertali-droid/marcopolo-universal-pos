<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountTransaction;
use App\Models\FiscalPeriod;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AccountController extends Controller
{
    /**
     * Chart of accounts with live balances.
     */
    public function index(Request $request)
    {
        AccountService::ensureSystemAccounts();

        $accounts = Account::withCount('transactions')
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->orderBy('code')
            ->get()
            ->map(fn (Account $a) => $this->present($a));

        return response()->json([
            'success' => true,
            'message' => 'Accounts retrieved',
            'data' => $accounts,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:20|unique:accounts,code',
            'name' => 'required|string|max:150',
            'type' => ['required', Rule::in(Account::TYPES)],
            'opening_balance' => 'nullable|numeric',
        ]);

        $account = Account::create([
            'code' => strtoupper($data['code']),
            'name' => $data['name'],
            'type' => $data['type'],
            'opening_balance' => round((float) ($data['opening_balance'] ?? 0), 2),
            'is_system' => false,
            'is_active' => true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Account created',
            'data' => $this->present($account),
        ], 201);
    }

    public function update(Request $request, Account $account)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:150',
            'opening_balance' => 'sometimes|numeric',
            'is_active' => 'sometimes|boolean',
        ]);

        $account->update([
            'name' => $data['name'] ?? $account->name,
            'opening_balance' => array_key_exists('opening_balance', $data) ? round((float) $data['opening_balance'], 2) : $account->opening_balance,
            'is_active' => $data['is_active'] ?? $account->is_active,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Account updated',
            'data' => $this->present($account->fresh()),
        ]);
    }

    /**
     * Account statement: running balance per transaction.
     */
    public function statement(Request $request, Account $account)
    {
        $per = min(max((int) $request->input('per_page', 50), 1), 200);

        $transactions = $account->transactions()
            ->with('user:id,name')
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->string('to')))
            ->latest('date')
            ->latest('id')
            ->paginate($per)
            ->withQueryString();

        $opening = (float) $account->opening_balance;
        $running = $opening;

        $rows = collect($transactions->items())->map(function ($t) use (&$running, $account) {
            $delta = $t->type === 'debit' ? (float) $t->amount : - (float) $t->amount;
            $running = round($running + ($account->isDebitNormal() ? $delta : -$delta), 2);

            return [
                'id' => $t->id,
                'date' => $t->date,
                'type' => $t->type,
                'amount' => $t->amount,
                'description' => $t->description,
                'reference' => $t->reference,
                'by' => $t->user?->name,
                'balance' => $running,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Account statement',
            'data' => [
                'account' => $this->present($account),
                'opening_balance' => $opening,
                'balance' => $account->balance(),
                'items' => $rows,
                'meta' => [
                    'current_page' => $transactions->currentPage(),
                    'last_page' => $transactions->lastPage(),
                    'per_page' => $transactions->perPage(),
                    'total' => $transactions->total(),
                ],
            ],
        ]);
    }

    /**
     * Balanced transfer between two accounts.
     */
    public function transfer(Request $request)
    {
        $data = $request->validate([
            'from_account_id' => 'required|integer|exists:accounts,id',
            'to_account_id' => 'required|integer|different:from_account_id|exists:accounts,id',
            'amount' => 'required|numeric|gt:0',
            'date' => 'nullable|date',
            'description' => 'nullable|string|max:300',
        ]);

        $from = Account::findOrFail($data['from_account_id']);
        $to = Account::findOrFail($data['to_account_id']);

        $result = AccountService::transfer(
            $from->code,
            $to->code,
            (float) $data['amount'],
            $data['date'] ?? null,
            $data['description'] ?? null,
            $request->user()->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Transfer recorded',
            'data' => $result,
        ], 201);
    }

    /**
     * Trial balance: total debits vs credits (should net to zero) + per-type totals.
     */
    public function trialBalance(Request $request)
    {
        AccountService::ensureSystemAccounts();
        $accounts = Account::orderBy('code')->get();

        $totalDebits = 0;
        $totalCredits = 0;
        foreach ($accounts as $a) {
            $totalDebits += (float) $a->opening_balance * ($a->isDebitNormal() ? 1 : 0) + (float) $a->transactions()->where('type', 'debit')->sum('amount');
            $totalCredits += (float) $a->opening_balance * ($a->isDebitNormal() ? 0 : 1) + (float) $a->transactions()->where('type', 'credit')->sum('amount');
        }

        return response()->json([
            'success' => true,
            'message' => 'Trial balance',
            'data' => [
                'accounts' => $accounts->map(fn (Account $a) => $this->present($a)),
                'total_debits' => round($totalDebits, 2),
                'total_credits' => round($totalCredits, 2),
            ],
        ]);
    }

    /**
     * Income statement: income − expenses for a period (defaults to all time).
     */
    public function incomeStatement(Request $request)
    {
        AccountService::ensureSystemAccounts();
        $from = $request->filled('from') ? $request->string('from') : null;
        $to = $request->filled('to') ? $request->string('to') : null;

        $income = $this->typeTotal('income', $from, $to);
        $expense = $this->typeTotal('expense', $from, $to);

        return response()->json([
            'success' => true,
            'message' => 'Income statement',
            'data' => [
                'income' => $income,
                'expenses' => $expense,
                'net_profit' => round($income - $expense, 2),
            ],
        ]);
    }

    /**
     * Fiscal periods (open/closed) for reporting.
     */
    public function fiscalPeriods(Request $request)
    {
        $periods = FiscalPeriod::orderByDesc('start_date')->get();
        $current = FiscalPeriod::open()->orderByDesc('start_date')->first();

        return response()->json([
            'success' => true,
            'message' => 'Fiscal periods retrieved',
            'data' => [
                'current' => $current,
                'periods' => $periods,
            ],
        ]);
    }

    /**
     * Open a new fiscal period. Only one period may be open at a time.
     */
    public function openFiscalPeriod(Request $request)
    {
        if (FiscalPeriod::open()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'A fiscal period is already open.',
            ], 422);
        }

        $data = $request->validate([
            'name' => 'required|string|max:120',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
        ]);

        $period = FiscalPeriod::create([
            'name' => $data['name'],
            'start_date' => $data['start_date'],
            'end_date' => $data['end_date'],
            'status' => FiscalPeriod::STATUS_OPEN,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Fiscal period opened',
            'data' => $period,
        ], 201);
    }

    /**
     * Close a fiscal period (prevents further posting into it).
     */
    public function closeFiscalPeriod(FiscalPeriod $fiscalPeriod)
    {
        if ($fiscalPeriod->status === FiscalPeriod::STATUS_CLOSED) {
            return response()->json([
                'success' => false,
                'message' => 'This fiscal period is already closed.',
            ], 422);
        }

        $fiscalPeriod->update([
            'status' => FiscalPeriod::STATUS_CLOSED,
            'closed_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Fiscal period closed',
            'data' => $fiscalPeriod->fresh(),
        ]);
    }

    /**
     * Journal entries (general ledger headers) with their lines.
     */
    public function journalEntries(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = JournalEntry::with(['user:id,name', 'lines.account:id,code,name'])
            ->when($request->filled('from'), fn ($q) => $q->whereDate('date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('date', '<=', $request->string('to')))
            ->latest('date')->latest('id')
            ->paginate($per)->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Journal entries retrieved',
            'data' => [
                'items' => $paginator->items(),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    /**
     * Create a balanced journal entry and post it to the general ledger.
     * Total debits must equal total credits (> 0). Runs in a transaction.
     */
    public function storeJournalEntry(Request $request)
    {
        $data = $request->validate([
            'date' => 'required|date',
            'reference' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:300',
            'lines' => 'required|array|min:2',
            'lines.*.account_id' => 'required|integer|exists:accounts,id',
            'lines.*.debit' => 'nullable|numeric|min:0',
            'lines.*.credit' => 'nullable|numeric|min:0',
        ]);

        $debits = 0.0;
        $credits = 0.0;

        foreach ($data['lines'] as $i => $line) {
            $d = round((float) ($line['debit'] ?? 0), 2);
            $c = round((float) ($line['credit'] ?? 0), 2);
            if ($d > 0 && $c > 0) {
                throw ValidationException::withMessages(["lines.$i" => 'A line cannot be both debit and credit.']);
            }
            if ($d <= 0 && $c <= 0) {
                throw ValidationException::withMessages(["lines.$i" => 'A line must have a debit or a credit amount.']);
            }
            $debits += $d;
            $credits += $c;
        }

        if (round($debits, 2) !== round($credits, 2) || $debits <= 0) {
            throw ValidationException::withMessages([
                'lines' => 'The journal must balance: total debits ('.number_format($debits, 2).') must equal total credits ('.number_format($credits, 2).').',
            ]);
        }

        try {
            $entry = DB::transaction(function () use ($data, $request) {
                $journal = JournalEntry::create([
                    'date' => $data['date'],
                    'reference' => $data['reference'] ?? null,
                    'description' => $data['description'] ?? null,
                    'user_id' => $request->user()->id,
                    'status' => JournalEntry::STATUS_POSTED,
                ]);

                foreach ($data['lines'] as $line) {
                    $d = round((float) ($line['debit'] ?? 0), 2);
                    $c = round((float) ($line['credit'] ?? 0), 2);
                    $amount = max($d, $c);

                    JournalEntryLine::create([
                        'journal_entry_id' => $journal->id,
                        'account_id' => $line['account_id'],
                        'debit' => $d,
                        'credit' => $c,
                    ]);

                    AccountTransaction::create([
                        'account_id' => $line['account_id'],
                        'date' => $data['date'],
                        'type' => $d > 0 ? 'debit' : 'credit',
                        'amount' => $amount,
                        'description' => $data['description'] ?? 'Journal entry',
                        'reference' => $data['reference'] ?? 'JE-'.$journal->id,
                        'journal_entry_id' => $journal->id,
                        'user_id' => $request->user()->id,
                    ]);
                }

                return $journal;
            });
        } catch (ValidationException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage(), 'errors' => $e->errors()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Journal entry posted',
            'data' => $entry->load('lines.account:id,code,name', 'user:id,name'),
        ], 201);
    }

    /**
     * Balance sheet as of a date: assets = liabilities + equity + retained earnings.
     */
    public function balanceSheet(Request $request)
    {
        AccountService::ensureSystemAccounts();
        $asOf = $request->filled('as_of') ? $request->string('as_of') : now()->toDateString();

        $accounts = Account::orderBy('code')->get();
        $assets = $liabilities = $equity = 0.0;

        foreach ($accounts as $a) {
            $bal = $this->asOfBalance($a, $asOf);
            if ($a->type === 'asset') {
                $assets += $bal;
            } elseif ($a->type === 'liability') {
                $liabilities += $bal;
            } elseif ($a->type === 'equity') {
                $equity += $bal;
            }
        }

        $retained = $this->typeTotal('income', null, $asOf) - $this->typeTotal('expense', null, $asOf);
        $fmt = fn ($v) => number_format(round((float) $v, 2), 2, '.', '');

        return response()->json([
            'success' => true,
            'message' => 'Balance sheet',
            'data' => [
                'as_of' => $asOf,
                'assets' => $fmt($assets),
                'liabilities' => $fmt($liabilities),
                'equity' => $fmt($equity),
                'retained_earnings' => $fmt($retained),
                'total_liabilities_and_equity' => $fmt($liabilities + $equity + $retained),
                'balanced' => abs(round($assets - ($liabilities + $equity + $retained), 2)) < 0.01,
            ],
        ]);
    }

    /**
     * Cash flow over a period: inflows/outflows through cash + bank accounts.
     */
    public function cashFlow(Request $request)
    {
        AccountService::ensureSystemAccounts();
        $from = $request->filled('from') ? $request->string('from') : null;
        $to = $request->filled('to') ? $request->string('to') : null;

        $cashCodes = ['CASH', 'BANK'];
        $cashIds = Account::whereIn('code', $cashCodes)->pluck('id');

        $query = AccountTransaction::whereIn('account_id', $cashIds)
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to));

        $inflows = (float) (clone $query)->where('type', 'debit')->sum('amount');
        $outflows = (float) (clone $query)->where('type', 'credit')->sum('amount');
        $fmt = fn ($v) => number_format(round((float) $v, 2), 2, '.', '');

        return response()->json([
            'success' => true,
            'message' => 'Cash flow',
            'data' => [
                'from' => $from,
                'to' => $to,
                'inflows' => $fmt($inflows),
                'outflows' => $fmt($outflows),
                'net' => $fmt($inflows - $outflows),
            ],
        ]);
    }

    /**
     * Net movement for a type within a date range (income = credit-normal, expense = debit-normal).
     */
    private function typeTotal(string $type, ?string $from, ?string $to): float
    {
        $query = AccountTransaction::whereHas('account', fn ($q) => $q->where('type', $type))
            ->when($from, fn ($q) => $q->whereDate('date', '>=', $from))
            ->when($to, fn ($q) => $q->whereDate('date', '<=', $to));

        $debits = (float) (clone $query)->where('type', 'debit')->sum('amount');
        $credits = (float) (clone $query)->where('type', 'credit')->sum('amount');

        return round($type === 'income' ? $credits - $debits : $debits - $credits, 2);
    }

    /**
     * Account balance (opening + net movement) as of a given date.
     */
    private function asOfBalance(Account $a, string $date): float
    {
        $net = (float) $a->transactions()
            ->whereDate('date', '<=', $date)
            ->selectRaw("SUM(CASE WHEN type = 'debit' THEN amount ELSE -amount END) as net")
            ->value('net');

        $opening = (float) $a->opening_balance;

        return $a->isDebitNormal() ? $opening + $net : $opening - $net;
    }

    private function present(Account $a): array
    {
        return [
            'id' => $a->id,
            'code' => $a->code,
            'name' => $a->name,
            'type' => $a->type,
            'opening_balance' => $a->opening_balance,
            'is_system' => $a->is_system,
            'is_active' => $a->is_active,
            'transactions_count' => $a->transactions_count ?? $a->transactions()->count(),
            'balance' => $a->balance(),
        ];
    }
}
