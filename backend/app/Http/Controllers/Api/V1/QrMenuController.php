<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Deal;
use App\Models\HappyHour;
use App\Models\ModifierGroup;
use App\Models\PosOrder;
use App\Models\Product;
use App\Models\QrMenuToken;
use App\Models\RestaurantTable;
use App\Models\Setting;
use App\Models\CustomerFeedback;
use App\Services\InvoiceNumberService;
use App\Services\RestaurantService;
use App\Services\SaleLineService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Public QR-code / online ordering.
 *
 * A guest scans the QR on their table (or opens an online ordering link with a
 * token). The token resolves to the restaurant + table; the guest can read the
 * public menu, place an order (which becomes a real POS order, routed to the
 * kitchen through the normal KOT pipeline), and leave feedback.
 *
 * These endpoints are intentionally OUTSIDE auth:sanctum (guests have no
 * account) but are gated by a per-table token and scoped to the restaurant
 * business type. Nothing here can read other verticals' data.
 */
class QrMenuController extends Controller
{
    public function __construct(
        private RestaurantService $restaurant,
        private SaleLineService $lines,
    ) {}

    /**
     * Public menu for the restaurant vertical (categories + active products +
     * their modifier groups + active happy-hour discounts).
     */
    public function menu(Request $request)
    {
        // The public menu is gated by a valid per-table / online QR token.
        // Without one, an unauthenticated caller must not be able to read the
        // catalog (it is the guest's QR link that authorises the read).
        $this->assertRestaurantBusiness();
        $token = $this->resolveToken($request->input('token'), required: true);
        $table = $token->table;

        $products = Product::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->with(['category:id,name', 'modifierGroups.options'])
            ->orderBy('name')
            ->get();

        $hours = HappyHour::with('products:id')
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->get()
            ->filter(fn (HappyHour $h) => $h->isActiveAt());

        $discounts = [];
        foreach ($hours as $hour) {
            foreach ($hour->products->pluck('id') as $pid) {
                $discounts[$pid] = [
                    'happy_hour_id' => $hour->id,
                    'name' => $hour->name,
                    'discount_type' => $hour->discount_type,
                    'discount_value' => (float) $hour->discount_value,
                ];
            }
        }

        $categories = Category::where(Setting::activeBusinessScope())
            ->orderBy('name')
            ->get()
            ->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])
            ->values();

        $menu = $products->map(function (Product $p) use ($discounts) {
            $price = (float) ($p->selling_price ?? $p->price ?? 0);
            $discount = $discounts[$p->id] ?? null;
            $final = $price;
            if ($discount) {
                $final = $discount['discount_type'] === 'fixed'
                    ? max(0, round($price - (float) $discount['discount_value'], 2))
                    : round($price * (1 - (float) $discount['discount_value'] / 100), 2);
            }

            return [
                'id' => $p->id,
                'name' => $p->name,
                'description' => $p->description ?? null,
                'image' => $p->image ?? null,
                'price' => round($price, 2),
                'final_price' => $final,
                'happy_hour' => $discount,
                'category_id' => $p->category_id,
                'category' => $p->category?->name,
                'modifier_groups' => $p->modifierGroups->map(fn ($g) => [
                    'id' => $g->id,
                    'name' => $g->name,
                    'is_required' => (bool) $g->is_required,
                    'is_multiple' => (bool) $g->is_multiple,
                    'min_selections' => (int) $g->min_selections,
                    'max_selections' => $g->max_selections,
                    'options' => $g->options->map(fn ($o) => [
                        'id' => $o->id,
                        'name' => $o->name,
                        'extra_price' => (float) $o->extra_price,
                    ])->values(),
                ])->values(),
            ];
        })->values();

        $deals = Deal::with('items.product:id,name,selling_price')
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->get()
            ->filter(fn (Deal $d) => $d->isCurrentlyValid())
            ->map(fn (Deal $d) => [
                'id' => $d->id,
                'name' => $d->name,
                'description' => $d->description,
                'price' => (float) $d->price,
                'items' => $d->items->map(fn ($i) => ['product_id' => $i->product_id, 'name' => $i->product?->name, 'quantity' => $i->quantity])->values(),
            ])->values();

        return response()->json([
            'success' => true,
            'message' => 'Menu retrieved',
            'data' => [
                'restaurant' => Setting::value('business_name', 'Restaurant'),
                'table' => $table ? ['id' => $table->id, 'name' => $table->name, 'code' => $table->code] : null,
                'currency' => \App\Services\CurrencyService::code(),
                'categories' => $categories,
                'menu' => $menu,
                'deals' => $deals,
            ],
        ]);
    }

    /**
     * Place a QR / online order. Creates a real POS order (order_type dine_in
     * for a table token, takeaway for an online token without a table), routes
     * it to the kitchen via the existing KOT pipeline and returns the order.
     */
    public function placeOrder(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.modifiers' => 'nullable|array',
            'items.*.modifiers.*.option_id' => 'required|integer|exists:modifier_options,id',
            'items.*.modifiers.*.quantity' => 'nullable|numeric|min:1',
            'customer_name' => 'nullable|string|max:150',
            'customer_phone' => 'nullable|string|max:40',
            'notes' => 'nullable|string|max:1000',
            'channel' => 'nullable|in:qr,online',
        ]);

        $this->assertRestaurantBusiness();
        $token = $this->resolveToken($data['token'], required: true);
        $table = $token->table;

        $order = DB::transaction(function () use ($request, $data, $table, $token) {
            $orderType = $table ? 'dine_in' : 'takeaway';

            $order = PosOrder::create([
                'order_number' => app(InvoiceNumberService::class)->next(),
                'user_id' => $request->user()?->id ?? 1,
                'branch_id' => $table ? null : null,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'business_type') ? ['business_type' => Setting::activeBusinessType()] : []),
                'currency' => \App\Services\CurrencyService::code(),
                'exchange_rate' => \App\Services\CurrencyService::rate(\App\Services\CurrencyService::code()),
                'order_type' => $orderType,
                'channel' => $data['channel'] ?? ($table ? 'qr' : 'online'),
                'restaurant_table_id' => $table?->id,
                'guests_count' => 1,
                'subtotal' => 0,
                'tax' => 0,
                'discount_amount' => 0,
                'promotion_discount' => 0,
                'loyalty_discount' => 0,
                'total' => 0,
                'paid_amount' => 0,
                'credit_amount' => 0,
                'payment_method' => 'cash',
                'status' => 'pending',
                'priority' => 'normal',
            ]);

            if ($table) {
                $table->status = 'occupied';
                $table->save();
            }

            return $order;
        });

        foreach ($data['items'] as $line) {
            $product = Product::find($line['product_id']);
            if (! $product || ! $product->is_active) {
                throw ValidationException::withMessages(['items' => 'A selected product is no longer available.']);
            }
            $this->restaurant->appendLineToOrder(
                $order,
                $line,
                $this->lines->resolveLineModifiers($line, $product),
                $request->user()?->id ?? 1,
                $request->user()?->branch_id
            );
        }

        return response()->json([
            'success' => true,
            'message' => 'Order placed — thank you!',
            'data' => [
                'order_id' => $order->id,
                'order_number' => $order->order_number,
                'order_type' => $order->order_type,
                'table' => $table ? ['id' => $table->id, 'name' => $table->name] : null,
                'total' => $order->fresh()->total,
                'status' => 'pending',
            ],
        ], 201);
    }

    /**
     * Submit feedback via a table token (QR menu).
     */
    public function submitFeedback(Request $request)
    {
        $data = $request->validate([
            'token' => 'required|string|max:64',
            'rating' => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:2000',
            'pos_order_id' => 'nullable|integer|exists:pos_orders,id',
        ]);

        $this->assertRestaurantBusiness();
        $token = $this->resolveToken($data['token'], required: true);
        $table = $token->table;

        // A feedback row may only reference an order of the active business —
        // and, for a table token, one placed at that same table.
        if (! empty($data['pos_order_id'])) {
            $order = PosOrder::find($data['pos_order_id']);
            $inBusiness = $order && ($order->business_type === null || $order->business_type === Setting::activeBusinessType());
            $sameTable = ! $table || (int) $order?->restaurant_table_id === (int) $table->id;

            if (! $inBusiness || ! $sameTable) {
                throw ValidationException::withMessages(['pos_order_id' => 'The selected order is not valid for this table.']);
            }
        }

        $feedback = CustomerFeedback::create([
            'business_type' => Setting::activeBusinessType(),
            'pos_order_id' => $data['pos_order_id'] ?? null,
            'restaurant_table_id' => $table?->id,
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
            'channel' => 'qr',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Thank you for your feedback',
            'data' => ['id' => $feedback->id, 'rating' => $feedback->rating],
        ], 201);
    }

    /**
     * Admin: list QR tokens (with table) + create/rotate a token for a table.
     */
    public function tokens(Request $request)
    {
        $tokens = QrMenuToken::with('table:id,name,code')->latest()->get();

        return response()->json([
            'success' => true,
            'message' => 'QR tokens retrieved',
            'data' => $tokens->map(fn ($t) => $this->presentToken($t))->values(),
        ]);
    }

    public function generateToken(Request $request)
    {
        $data = $request->validate([
            'restaurant_table_id' => 'nullable|integer|exists:restaurant_tables,id',
            'expires_at' => 'nullable|date',
        ]);

        $token = QrMenuToken::create([
            'restaurant_table_id' => $data['restaurant_table_id'] ?? null,
            'token' => QrMenuToken::generateToken(),
            'is_active' => true,
            'expires_at' => $data['expires_at'] ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'QR token generated',
            'data' => $this->presentToken($token->load('table:id,name,code')),
        ], 201);
    }

    public function revokeToken(QrMenuToken $qrToken)
    {
        $qrToken->update(['is_active' => false]);

        return response()->json([
            'success' => true,
            'message' => 'QR token revoked',
            'data' => $this->presentToken($qrToken->fresh('table:id,name,code')),
        ]);
    }

    /**
     * QR / online ordering is a restaurant-only feature. Refuse to serve the
     * public endpoints when the install's active business is another vertical.
     */
    private function assertRestaurantBusiness(): void
    {
        if (Setting::activeBusinessType() !== \App\Support\BusinessType::RESTAURANT) {
            throw ValidationException::withMessages(['token' => 'QR ordering is not available for this business.']);
        }
    }

    private function resolveToken(?string $token, bool $required = false): ?QrMenuToken
    {
        if (! $token) {
            if ($required) {
                throw ValidationException::withMessages(['token' => 'A valid QR token is required.']);
            }

            return null;
        }

        $record = QrMenuToken::with('table:id,name,code')->where('token', $token)->first();
        if (! $record || ! $record->isUsable()) {
            if ($required) {
                throw ValidationException::withMessages(['token' => 'This QR token is invalid or has expired.']);
            }

            return null;
        }

        return $record;
    }

    private function presentToken(QrMenuToken $t): array
    {
        return [
            'id' => $t->id,
            'token' => $t->token,
            'restaurant_table_id' => $t->restaurant_table_id,
            'table' => $t->table ? ['id' => $t->table->id, 'name' => $t->table->name, 'code' => $t->table->code] : null,
            'is_active' => (bool) $t->is_active,
            'expires_at' => $t->expires_at?->toIso8601String(),
            'url' => url('/qr-menu?token='.$t->token),
        ];
    }
}
