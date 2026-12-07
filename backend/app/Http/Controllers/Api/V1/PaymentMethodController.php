<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use Illuminate\Http\Request;

class PaymentMethodController extends Controller
{
    /**
     * List tender methods. Cashiers need this to render the drawer, so it is
     * available to both roles; only active methods are listed for a cashier.
     */
    public function index(Request $request)
    {
        $query = PaymentMethod::query();

        if ($request->user()->role !== 'admin') {
            $query->where('is_active', true);
        }

        $methods = $query->orderBy('is_cash', 'desc')->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'message' => 'Payment methods retrieved',
            'data' => $methods->map(fn (PaymentMethod $m) => $this->present($m)),
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'code' => 'required|string|max:50|unique:payment_methods,code',
            'is_cash' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $method = PaymentMethod::create([
            'name' => $data['name'],
            'code' => strtolower(trim($data['code'])),
            'is_cash' => $data['is_cash'] ?? false,
            'is_active' => $data['is_active'] ?? true,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payment method created',
            'data' => $this->present($method),
        ], 201);
    }

    public function update(Request $request, PaymentMethod $paymentMethod)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:100',
            'code' => 'sometimes|string|max:50|unique:payment_methods,code,'.$paymentMethod->id,
            'is_cash' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ]);

        $paymentMethod->update($data);

        return response()->json([
            'success' => true,
            'message' => 'Payment method updated',
            'data' => $this->present($paymentMethod->fresh()),
        ]);
    }

    /**
     * Delete a method only when it has never been used; otherwise deactivate it
     * so historical tenders keep their reference.
     */
    public function destroy(PaymentMethod $paymentMethod)
    {
        if ($paymentMethod->payments()->exists()) {
            $paymentMethod->update(['is_active' => false]);

            return response()->json([
                'success' => true,
                'message' => 'Payment method deactivated (it has been used).',
                'data' => $this->present($paymentMethod->fresh()),
            ]);
        }

        $paymentMethod->delete();

        return response()->json([
            'success' => true,
            'message' => 'Payment method deleted',
        ]);
    }

    private function present(PaymentMethod $m): array
    {
        return [
            'id' => $m->id,
            'name' => $m->name,
            'code' => $m->code,
            'is_cash' => $m->is_cash,
            'is_active' => $m->is_active,
        ];
    }
}
