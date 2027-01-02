<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\CashRegisterChanged;
use App\Http\Controllers\Controller;
use App\Models\CashRegister;
use App\Models\CashRegisterEntry;
use App\Models\Expense;
use App\Models\PosOrder;
use Illuminate\Http\Request;

class CashRegisterController extends Controller
{
    /**
     * Upper bound for any single money value on a shift. Matches the widened
     * decimal(12,2) columns (max 9,999,999,999.99); validation rejects anything
     * larger with a 422 instead of letting MySQL fail with SQLSTATE[22003].
     */
    private const MAX_AMOUNT = 9999999999.99;

    /**
     * The authenticated user's currently-open register (null if none).
     */
    public function current(Request $request)
    {
        $register = CashRegister::with('user:id,name', 'entries.user:id,name')
            ->where('user_id', $request->user()->id)
            ->where('status', 'open')
            ->latest('id')
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Current register',
            'data' => $register ? $this->present($register) : null,
        ]);
    }

    /**
     * Open a shift. One open register per user at a time. Optionally ties the
     * shift to a physical register (the register the cashier is standing at).
     */
    public function open(Request $request)
    {
        $data = $request->validate([
            'opening_balance' => 'required|numeric|min:0|max:'.self::MAX_AMOUNT,
            'notes' => 'nullable|string|max:500',
            'register_id' => 'nullable|integer|exists:registers,id',
        ]);

        $exists = CashRegister::where('user_id', $request->user()->id)->where('status', 'open')->exists();
        if ($exists) {
            return response()->json(['success' => false, 'message' => 'You already have an open register.'], 422);
        }

        $register = CashRegister::create([
            'user_id' => $request->user()->id,
            'branch_id' => $request->user()->branch_id,
            'register_id' => $data['register_id'] ?? null,
            'opening_balance' => $data['opening_balance'],
            'notes' => $data['notes'] ?? null,
            'status' => 'open',
            'opened_at' => now(),
        ]);

        CashRegisterChanged::dispatch($register, 'open', $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Register opened',
            'data' => $this->present($register->load('user:id,name')),
        ], 201);
    }

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 15), 1), 100);

        $paginator = CashRegister::with('user:id,name')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest('opened_at')
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Registers retrieved',
            'data' => [
                'items' => collect($paginator->items())->map(fn (CashRegister $r) => $this->present($r)),
                'meta' => [
                    'current_page' => $paginator->currentPage(),
                    'last_page' => $paginator->lastPage(),
                    'per_page' => $paginator->perPage(),
                    'total' => $paginator->total(),
                ],
            ],
        ]);
    }

    public function show(Request $request, CashRegister $cashRegister)
    {
        $this->authorizeRegister($request, $cashRegister);

        return response()->json([
            'success' => true,
            'message' => 'Register retrieved',
            'data' => $this->present($cashRegister->load('user:id,name', 'entries.user:id,name')),
        ]);
    }

    public function cashIn(Request $request, CashRegister $cashRegister)
    {
        return $this->entry($request, $cashRegister, 'in');
    }

    public function cashOut(Request $request, CashRegister $cashRegister)
    {
        return $this->entry($request, $cashRegister, 'out');
    }

    /**
     * Close a shift: compute sales, expected vs actual, and the variance.
     */
    public function close(Request $request, CashRegister $cashRegister)
    {
        $this->authorizeRegister($request, $cashRegister);

        if ($cashRegister->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'This register is already closed.'], 422);
        }

        $data = $request->validate([
            'actual_balance' => 'required|numeric|min:0|max:'.self::MAX_AMOUNT,
            'notes' => 'nullable|string|max:500',
        ]);

        $sales = $this->salesFor($cashRegister);
        $expenses = $this->expensesFor($cashRegister);

        $expected = round(
            (float) $cashRegister->opening_balance
            + (float) $cashRegister->cash_in
            + $sales['cash']
            - (float) $cashRegister->cash_out
            - $expenses,
            2
        );

        $actual = round((float) $data['actual_balance'], 2);

        $cashRegister->update([
            'cash_sales' => $sales['cash'],
            'card_sales' => $sales['card'],
            'mobile_sales' => $sales['mobile'],
            'expenses' => $expenses,
            'expected_balance' => $expected,
            'actual_balance' => $actual,
            'difference' => round($actual - $expected, 2),
            'closed_at' => now(),
            'status' => 'closed',
            'notes' => $data['notes'] ?? $cashRegister->notes,
        ]);

        CashRegisterChanged::dispatch($cashRegister, 'close', $request->user());

        $payload = $this->present($cashRegister->fresh('user:id,name', 'entries.user:id,name'));
        // New tender breakdown (additive; the frontend ignores unknown keys).
        $payload['bank_transfer_sales'] = $sales['bank_transfer'];
        $payload['credit_sales'] = $sales['credit'];
        $payload['payments_by_method'] = $sales['by_method'];

        return response()->json([
            'success' => true,
            'message' => 'Register closed',
            'data' => $payload,
        ]);
    }

    private function entry(Request $request, CashRegister $cashRegister, string $type)
    {
        $this->authorizeRegister($request, $cashRegister);

        if ($cashRegister->status !== 'open') {
            return response()->json(['success' => false, 'message' => 'This register is closed.'], 422);
        }

        $data = $request->validate([
            'amount' => 'required|numeric|gt:0|max:'.self::MAX_AMOUNT,
            'reason' => 'nullable|string|max:300',
        ]);

        $entry = CashRegisterEntry::create([
            'cash_register_id' => $cashRegister->id,
            'user_id' => $request->user()->id,
            'type' => $type,
            'amount' => $data['amount'],
            'reason' => $data['reason'] ?? null,
        ]);

        if ($type === 'in') {
            $cashRegister->increment('cash_in', $data['amount']);
        } else {
            $cashRegister->increment('cash_out', $data['amount']);
        }

        return response()->json([
            'success' => true,
            'message' => ucfirst($type).' recorded',
            'data' => $this->present($cashRegister->fresh('user:id,name', 'entries.user:id,name')),
        ], 201);
    }

    /**
     * Cashiers may only operate their own register; admins may operate any.
     */
    private function authorizeRegister(Request $request, CashRegister $register): void
    {
        $user = $request->user();
        $allowed = $register->user_id === $user->id
            || ($user->isAdmin() && $user->canAccessBranch($register->branch_id));

        abort_unless($allowed, 403);
    }

    /**
     * Sales attributed to this shift, split by tender method.
     *
     * Orders recorded AFTER the payments feature carry `payments` lines and are
     * bucketed from those (so split tenders are exact). Legacy orders fall back
     * to the single `payment_method` column. Only non-refunded orders count.
     */
    private function salesFor(CashRegister $register): array
    {
        $orders = PosOrder::inActiveBusiness()
            ->with('payments.paymentMethod:id,name,code,is_cash')
            ->where('cash_register_id', $register->id)
            ->where('status', '!=', 'refunded')
            ->get();

        $buckets = ['cash' => 0.0, 'card' => 0.0, 'mobile' => 0.0, 'bank_transfer' => 0.0, 'credit' => 0.0];

        foreach ($orders as $order) {
            $payments = $order->relationLoaded('payments') ? $order->payments : $order->payments()->get();

            if ($payments->isNotEmpty()) {
                foreach ($payments as $payment) {
                    if ($payment->status !== 'paid') {
                        continue;
                    }
                    $net = round((float) $payment->amount - (float) $payment->change_amount, 2);
                    $code = $payment->paymentMethod?->code;
                    $key = $this->bucketFor($code);
                    $buckets[$key] += $net;
                }
            } else {
                // Legacy order (no tender lines): bucket by its single method.
                $amount = (float) $order->paid_amount > 0 ? (float) $order->paid_amount : (float) $order->total;
                $key = $this->bucketFor($order->payment_method);
                $buckets[$key] += $amount;
            }
        }

        $fmt = fn ($v) => number_format(round((float) $v, 2), 2, '.', '');

        return [
            'cash' => $fmt($buckets['cash']),
            'card' => $fmt($buckets['card']),
            'mobile' => $fmt($buckets['mobile']),
            'bank_transfer' => $fmt($buckets['bank_transfer']),
            'credit' => $fmt($buckets['credit']),
            'by_method' => [
                'cash' => $fmt($buckets['cash']),
                'card' => $fmt($buckets['card']),
                'mobile' => $fmt($buckets['mobile']),
                'bank_transfer' => $fmt($buckets['bank_transfer']),
                'credit' => $fmt($buckets['credit']),
            ],
        ];
    }

    private function bucketFor(?string $code): string
    {
        return match ($code) {
            'cash' => 'cash',
            'card' => 'card',
            'mobile', 'mobile_wallet' => 'mobile',
            'bank_transfer' => 'bank_transfer',
            'credit', 'partial' => 'credit',
            default => 'cash',
        };
    }

    /**
     * Cash-drawer expenses recorded during the shift window.
     */
    private function expensesFor(CashRegister $register): float
    {
        $end = $register->closed_at ?? now();
        // Only the active business's expenses count against this shift.
        $total = Expense::whereBetween('created_at', [$register->opened_at, $end])
            ->where(\App\Models\Setting::activeBusinessScope())
            ->sum('amount');

        return round((float) $total, 2);
    }

    private function present(CashRegister $r): array
    {
        return [
            'id' => $r->id,
            'cashier' => $r->user?->name,
            'branch_id' => $r->branch_id,
            'branch' => $r->relationLoaded('branch') ? $r->branch?->name : ($r->branch_id ? $r->branch?->name : null),
            'register_id' => $r->register_id,
            'register' => $r->relationLoaded('register') ? $r->register?->name : null,
            'opening_balance' => $r->opening_balance,
            'cash_in' => $r->cash_in,
            'cash_out' => $r->cash_out,
            'cash_sales' => $r->cash_sales,
            'card_sales' => $r->card_sales,
            'mobile_sales' => $r->mobile_sales,
            'expenses' => $r->expenses,
            'expected_balance' => $r->expected_balance,
            'actual_balance' => $r->actual_balance,
            'difference' => $r->difference,
            'notes' => $r->notes,
            'status' => $r->status,
            'opened_at' => $r->opened_at,
            'closed_at' => $r->closed_at,
            'entries' => $r->relationLoaded('entries')
                ? $r->entries->map(fn ($e) => ['id' => $e->id, 'type' => $e->type, 'amount' => $e->amount, 'reason' => $e->reason, 'by' => $e->user?->name, 'created_at' => $e->created_at])
                : null,
        ];
    }
}
