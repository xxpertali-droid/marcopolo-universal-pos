<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\CustomerFeedback;
use App\Models\PosOrder;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\Request;

class FeedbackController extends Controller
{
    use GuardsBusinessType;

    /**
     * Feedback list (admin). Optional filters: rating, table_id, from/to.
     */
    public function index(Request $request)
    {
        $query = CustomerFeedback::with('order:id,order_number,total', 'table:id,name', 'waiter:id,name', 'customer:id,name')
            ->where(function ($q) {
                $q->where('business_type', Setting::activeBusinessType())
                  ->orWhereNull('business_type');
            });

        if ($request->has('rating')) {
            $query->where('rating', (int) $request->input('rating'));
        }
        if ($request->has('table_id')) {
            $query->where('restaurant_table_id', $request->input('table_id'));
        }
        if ($request->has('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }
        if ($request->has('to')) {
            $query->whereDate('created_at', '<=', $request->input('to'));
        }

        $rows = $query->latest()->limit(500)->get();

        $avg = $rows->count() ? round($rows->avg('rating'), 2) : 0;
        $distribution = [];
        for ($i = 1; $i <= 5; $i++) {
            $distribution[$i] = $rows->where('rating', $i)->count();
        }

        return response()->json([
            'success' => true,
            'message' => 'Feedback retrieved',
            'data' => [
                'items' => $rows->map(fn ($f) => $this->present($f))->values(),
                'summary' => [
                    'count' => $rows->count(),
                    'average_rating' => $avg,
                    'distribution' => $distribution,
                ],
            ],
        ]);
    }

    /**
     * Record customer feedback. Public-friendly: can be submitted by POS staff
     * (auth) or from the QR menu using a table token (see QrMenuController).
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'restaurant_table_id' => 'nullable|integer|exists:restaurant_tables,id',
            'waiter_id' => 'nullable|integer|exists:users,id',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
            'channel' => 'nullable|in:pos,qr,online',
        ]);

        if (! empty($data['pos_order_id'])) {
            $order = PosOrder::findOrFail($data['pos_order_id']);
            $this->assertInActiveBusiness($order);
            $data['restaurant_table_id'] ??= $order->restaurant_table_id;
            $data['waiter_id'] ??= $order->waiter_id;
            $data['customer_id'] ??= $order->customer_id;
        }

        $feedback = CustomerFeedback::create([
            'business_type' => Setting::activeBusinessType(),
            'pos_order_id' => $data['pos_order_id'] ?? null,
            'customer_id' => $data['customer_id'] ?? null,
            'restaurant_table_id' => $data['restaurant_table_id'] ?? null,
            'waiter_id' => $data['waiter_id'] ?? null,
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
            'channel' => $data['channel'] ?? 'pos',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Thank you for your feedback',
            'data' => $this->present($feedback->load('order:id,order_number', 'table:id,name', 'waiter:id,name')),
        ], 201);
    }

    public function destroy(CustomerFeedback $feedback)
    {
        $this->assertInActiveBusiness($feedback);
        $feedback->delete();

        return response()->json(['success' => true, 'message' => 'Feedback deleted']);
    }

    private function present(CustomerFeedback $f): array
    {
        return [
            'id' => $f->id,
            'pos_order_id' => $f->pos_order_id,
            'order_number' => $f->order?->order_number,
            'customer_id' => $f->customer_id,
            'customer_name' => $f->customer?->name,
            'restaurant_table_id' => $f->restaurant_table_id,
            'table_name' => $f->table?->name,
            'waiter_id' => $f->waiter_id,
            'waiter_name' => $f->waiter?->name,
            'rating' => $f->rating,
            'comment' => $f->comment,
            'channel' => $f->channel,
            'created_at' => $f->created_at,
        ];
    }
}
