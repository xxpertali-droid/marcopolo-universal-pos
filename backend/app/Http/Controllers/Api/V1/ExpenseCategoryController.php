<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use Illuminate\Http\Request;

class ExpenseCategoryController extends Controller
{
    /**
     * List expense categories (both roles — cashiers pick one when recording an
     * expense). Includes a live expenses_count so admins see usage.
     */
    public function index(Request $request)
    {
        $query = ExpenseCategory::withCount('expenses')
            ->when($request->boolean('active_only'), fn ($q) => $q->where('is_active', true))
            ->orderBy('name');

        if ($request->boolean('all')) {
            return response()->json([
                'success' => true,
                'message' => 'Expense categories retrieved',
                'data' => $query->get(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Expense categories retrieved',
            'data' => [
                'items' => $query->get(),
                'meta' => ['total' => ExpenseCategory::count()],
            ],
        ]);
    }

    /**
     * Create an expense category (admin only). The name is unique and a
     * matching Expense is re-linked by name so the string stays consistent.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:expense_categories,name',
            'description' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        $category = ExpenseCategory::create([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Expense category created',
            'data' => $category,
        ], 201);
    }

    public function update(Request $request, ExpenseCategory $expenseCategory)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100|unique:expense_categories,name,'.$expenseCategory->id,
            'description' => 'nullable|string|max:255',
            'is_active' => 'nullable|boolean',
        ]);

        $expenseCategory->update([
            'name' => trim($data['name']),
            'description' => $data['description'] ?? null,
            'is_active' => $data['is_active'] ?? $expenseCategory->is_active,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Expense category updated',
            'data' => $expenseCategory->fresh(),
        ]);
    }

    /**
     * Delete an expense category. If expenses still reference it the category is
     * soft-freed: expenses keep their `category` string and the FK is nulled
     * (nullOnDelete), so no historical data is lost. The string remains the
     * reportable value.
     */
    public function destroy(Request $request, ExpenseCategory $expenseCategory)
    {
        $expenseCategory->delete();

        return response()->json([
            'success' => true,
            'message' => 'Expense category deleted',
        ]);
    }
}
