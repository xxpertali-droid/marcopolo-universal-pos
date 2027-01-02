<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Services\AccountService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public const CATEGORIES = [
        'general', 'utilities', 'rent', 'salaries', 'inventory', 'transport',
        'marketing', 'maintenance', 'taxes', 'other',
    ];

    /**
     * List expenses, newest first, with optional filters.
     */
    public function index(Request $request)
    {
        $query = Expense::with('user:id,name')
            ->inActiveBusiness()
            ->when($request->filled('category'), fn ($q) => $q->where('category', $request->string('category')))
            ->when($request->filled('from'), fn ($q) => $q->whereDate('expense_date', '>=', $request->string('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('expense_date', '<=', $request->string('to')))
            ->latest();

        if ($request->has('page') || $request->has('per_page')) {
            $per = min(max((int) $request->input('per_page', 20), 1), 100);
            $paginator = $query->paginate($per)->withQueryString();

            return response()->json([
                'success' => true,
                'message' => 'Expenses retrieved',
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

        return response()->json([
            'success' => true,
            'message' => 'Expenses retrieved',
            'data' => $query->limit(200)->get(),
        ]);
    }

    /**
     * Record a business expense.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            // When a managed category id is given the denormalized `category`
            // string is taken from the record (so a CUSTOM category — e.g. one
            // created via the quick-add — is never rejected). Only when no id is
            // present must the string be one of the default categories.
            'category' => [
                'nullable', 'string', 'max:100',
                Rule::when($request->filled('expense_category_id'), [], ['in:'.implode(',', self::CATEGORIES)]),
            ],
            'expense_category_id' => 'nullable|integer|exists:expense_categories,id',
            'description' => 'nullable|string|max:500',
            'amount' => 'required|numeric|min:0.01',
            'expense_date' => 'required|date',
            'reference' => 'nullable|string|max:100',
        ]);

        $expense = DB::transaction(function () use ($request, $data) {
            // Resolve the category: prefer the FK, else the legacy string. When a
            // category id is given the denormalized `category` string is synced to
            // its name so legacy string-based filters/reports keep working.
            $categoryId = $data['expense_category_id'] ?? null;
            $categoryName = $data['category'] ?? 'general';
            if ($categoryId) {
                $cat = ExpenseCategory::find($categoryId);
                if ($cat) {
                    $categoryName = $cat->name;
                } else {
                    $categoryId = null;
                }
            }

            $expense = Expense::create([
                'user_id' => $request->user()->id,
                'category' => $categoryName,
                'expense_category_id' => $categoryId,
                'description' => $data['description'] ?? null,
                'amount' => round((float) $data['amount'], 2),
                'expense_date' => $data['expense_date'],
                'reference' => $data['reference'] ?? null,
                // Tag with the vertical this expense was recorded in, so the
                // list + dashboard/P&L totals never sum another vertical's
                // expenses. Skipped when the additive migration has not run.
                ...(\Illuminate\Support\Facades\Schema::hasColumn('expenses', 'business_type')
                    ? ['business_type' => \App\Models\Setting::activeBusinessType()]
                    : []),
            ]);

            // Double entry: expense account (debit) and cash drawer (credit).
            $ref = 'EXP-'.$expense->id;
            AccountService::post('EXPENSE', 'debit', $expense->amount, $expense->expense_date->toDateString(), $expense->description, $ref, $request->user()->id);
            AccountService::post('CASH', 'credit', $expense->amount, $expense->expense_date->toDateString(), $expense->description, $ref, $request->user()->id);

            return $expense;
        });

        \App\Events\ExpenseRecorded::dispatch($expense, $request->user());

        return response()->json([
            'success' => true,
            'message' => 'Expense recorded',
            'data' => $expense->load('user:id,name', 'expenseCategory:id,name'),
        ], 201);
    }

    public function destroy(Request $request, Expense $expense)
    {
        $this->assertInActiveBusiness($expense);

        DB::transaction(function () use ($request, $expense) {
            // Reverse the ledger posting before removing the expense.
            $ref = 'REV-EXP-'.$expense->id;
            AccountService::post('CASH', 'debit', $expense->amount, $expense->expense_date->toDateString(), 'Reverse '.$expense->description, $ref, $request->user()->id);
            AccountService::post('EXPENSE', 'credit', $expense->amount, $expense->expense_date->toDateString(), 'Reverse '.$expense->description, $ref, $request->user()->id);
            $expense->delete();
        });

        return response()->json([
            'success' => true,
            'message' => 'Expense deleted',
        ]);
    }

    /**
     * Bulk expense actions (admin only). Expenses are scoped to the active
     * business type by HandlesBulkActions. Each deleted expense reverses its
     * double-entry ledger posting so the books stay balanced.
     *
     * Supported actions (whitelisted):
     *   - delete     reverse the ledger + remove each expense
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, Expense::query()->inActiveBusiness(), [
            'delete' => function (Collection $rows) use ($request) {
                $deleted = 0;
                foreach ($rows as $row) {
                    DB::transaction(function () use ($request, $row) {
                        $ref = 'REV-EXP-'.$row->id;
                        AccountService::post('CASH', 'debit', $row->amount, $row->expense_date->toDateString(), 'Reverse '.$row->description, $ref, $request->user()->id);
                        AccountService::post('EXPENSE', 'credit', $row->amount, $row->expense_date->toDateString(), 'Reverse '.$row->description, $ref, $request->user()->id);
                        $row->delete();
                    });
                    $deleted++;
                }

                return ['processed' => $deleted];
            },
        ], 'expenses');
    }
}
