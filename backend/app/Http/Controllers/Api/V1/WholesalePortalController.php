<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Services\Wholesale\WholesaleCreditService;
use App\Services\Wholesale\WholesaleDistributionService;
use App\Services\Wholesale\WholesalePricingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * B2B customer portal. A customer is issued a long-lived portal token by an
 * admin; the token authenticates the public catalog / statement / order
 * endpoints (no user session needed). All data is strictly scoped to the
 * token's customer.
 */
class WholesalePortalController extends Controller
{
    public const MAX_LOGIN_ATTEMPTS = 5;
    public const LOGIN_WINDOW_SECONDS = 300; // 5 minutes

    public function __construct(
        private WholesalePricingService $pricing,
        private WholesaleDistributionService $distribution,
        private WholesaleCreditService $credit,
    ) {}

    // ---- Admin: token management -------------------------------------------

    public function issueToken(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);

        $token = $customer->portal_token ?: Str::random(48);
        $customer->update(['portal_token' => $token]);

        return response()->json([
            'success' => true,
            'message' => 'Portal token issued',
            'data' => [
                'customer_id' => $customer->id,
                'portal_token' => $token,
                'portal_path' => '/portal/'.$token,
            ],
        ]);
    }

    public function revokeToken(Customer $customer)
    {
        $this->assertOwns($customer->business_type);
        $customer->update(['portal_token' => null]);

        return response()->json(['success' => true, 'message' => 'Portal token revoked']);
    }

    /**
     * Set (or change) a customer's portal password and ensure they have a
     * portal token. The password is hashed; the token remains the bearer for
     * the public catalog/statement/order endpoints.
     */
    public function setPassword(Request $request, Customer $customer)
    {
        $this->assertOwns($customer->business_type);

        $data = $request->validate([
            'password' => 'required|string|min:8|max:72',
        ]);

        $token = $customer->portal_token ?: Str::random(48);
        $customer->update([
            'portal_password' => Hash::make($data['password']),
            'portal_token' => $token,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Portal password set',
            'data' => [
                'customer_id' => $customer->id,
                'portal_token' => $token,
            ],
        ]);
    }

    // ---- Public portal endpoints -------------------------------------------

    /**
     * Customer portal login: identifier is the customer's email or phone plus
     * their portal password. Returns the portal token used by the public
     * endpoints.
     */
    public function login(Request $request)
    {
        $data = $request->validate([
            'identifier' => 'required|string|max:255',
            'password' => 'required|string',
        ]);

        // Brute-force protection: lock the (IP + identifier) pair after five
        // failures, mirroring the staff login limiter in AuthController.
        $key = 'portal-login:'.sha1($request->ip().'|'.Str::lower($data['identifier']));
        if (RateLimiter::tooManyAttempts($key, self::MAX_LOGIN_ATTEMPTS)) {
            $seconds = RateLimiter::availableIn($key);

            return response()->json([
                'success' => false,
                'message' => "Too many login attempts. Try again in {$seconds} seconds.",
                'retry_after' => $seconds,
            ], 429);
        }

        // Only customers of the active business type (or legacy untagged ones)
        // may use this portal.
        $customer = Customer::where(Setting::activeBusinessScope())
            ->where(fn ($q) => $q->where('email', $data['identifier'])->orWhere('phone', $data['identifier']))
            ->first();

        if (! $customer || ! $customer->portal_password || ! Hash::check($data['password'], $customer->portal_password)) {
            RateLimiter::hit($key, self::LOGIN_WINDOW_SECONDS);

            return response()->json(['success' => false, 'message' => 'Invalid portal credentials.'], 422);
        }

        RateLimiter::clear($key);

        $token = $customer->portal_token ?: Str::random(48);
        $customer->update(['portal_token' => $token, 'portal_last_login_at' => now()]);

        return response()->json([
            'success' => true,
            'message' => 'Portal login successful',
            'data' => [
                'customer_id' => $customer->id,
                'name' => $customer->name,
                'portal_token' => $token,
                'portal_path' => '/portal/'.$token,
            ],
        ]);
    }

    public function catalog(Request $request, string $token)
    {
        $customer = $this->resolve($token);
        $scope = $this->scopeFor($customer);

        $products = Product::where('is_active', true)
            ->where(fn ($q) => $q->where('business_type', $scope)->orWhereNull('business_type'))
            ->when($request->filled('q'), function ($q) use ($request) {
                $s = $request->string('q');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$s}%")->orWhere('sku', 'like', "%{$s}%"));
            })
            ->orderBy('name')
            ->limit(300)
            ->get()
            ->map(function (Product $p) use ($customer) {
                $price = $this->pricing->resolve($customer, $p, max(1, (float) $p->min_order_qty));

                return [
                    'id' => $p->id,
                    'name' => $p->name,
                    'sku' => $p->sku,
                    'unit' => $p->unit?->symbol ?? $p->unit?->name,
                    'min_order_qty' => (int) $p->min_order_qty,
                    'price' => $price['unit_price'],
                    'price_source' => $price['source'],
                    'available_stock' => round((float) $p->stock_quantity, 3),
                    'image_url' => $p->image_url,
                ];
            });

        return response()->json([
            'success' => true,
            'message' => 'Portal catalog',
            'data' => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name],
                'products' => $products,
            ],
        ]);
    }

    public function statement(string $token)
    {
        $customer = $this->resolve($token);
        $entries = $customer->ledgerEntries()->orderBy('created_at')->get();

        return response()->json([
            'success' => true,
            'message' => 'Portal statement',
            'data' => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name, 'price_level' => $customer->price_level],
                'outstanding' => round((float) $customer->balance, 2),
                'credit_limit' => $customer->effectiveCreditLimit(),
                'credit_due_days' => (int) $customer->credit_due_days,
                'credit_hold' => (bool) $customer->credit_hold,
                'aging' => $this->credit->ageEntries($entries),
                'entries' => $entries->map(fn ($e) => [
                    'type' => $e->type,
                    'amount' => (float) $e->amount,
                    'balance_after' => (float) $e->balance_after,
                    'due_date' => $e->due_date?->toDateString(),
                    'reference' => $e->reference,
                    'description' => $e->description,
                    'created_at' => $e->created_at,
                ])->values(),
            ],
        ]);
    }

    public function orders(string $token)
    {
        $customer = $this->resolve($token);
        $orders = SalesOrder::with('items')
            ->where('customer_id', $customer->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get();

        return response()->json(['success' => true, 'message' => 'Portal orders', 'data' => $orders]);
    }

    public function storeOrder(Request $request, string $token)
    {
        $customer = $this->resolve($token);

        $data = $request->validate([
            'notes' => 'nullable|string|max:500',
            'required_date' => 'nullable|date',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|numeric|gt:0',
        ]);

        $order = $this->distribution->createOrder([
            'customer_id' => $customer->id,
            'notes' => $data['notes'] ?? null,
            'required_date' => $data['required_date'] ?? null,
            'items' => $data['items'],
        ], null);

        return response()->json(['success' => true, 'message' => 'Order placed', 'data' => $order], 201);
    }

    private function resolve(string $token): Customer
    {
        $customer = Customer::where('portal_token', $token)->first();
        abort_unless($customer, 404, 'Invalid portal token.');

        return $customer;
    }

    private function scopeFor(Customer $customer): ?string
    {
        return $customer->business_type ?: Setting::activeBusinessType();
    }

    private function assertOwns(?string $businessType): void
    {
        if ($businessType && $businessType !== Setting::activeBusinessType()) {
            abort(403, 'This customer belongs to another business type.');
        }
    }
}
