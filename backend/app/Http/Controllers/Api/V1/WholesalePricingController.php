<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\BulkDiscount;
use App\Models\Customer;
use App\Models\CustomerPriceList;
use App\Models\Product;
use App\Models\ProductPriceTier;
use App\Models\Setting;
use App\Services\Wholesale\WholesalePricingService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Wholesale pricing configuration: tiered pricing, customer price lists,
 * bulk discounts and a price-preview endpoint that explains which rule won.
 */
class WholesalePricingController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private WholesalePricingService $pricing) {}

    public function levels()
    {
        return response()->json([
            'success' => true,
            'message' => 'Price levels',
            'data' => [
                ['code' => 'retail', 'label' => 'Retail'],
                ['code' => 'wholesale', 'label' => 'Wholesale'],
                ['code' => 'dealer', 'label' => 'Dealer'],
                ['code' => 'distributor', 'label' => 'Distributor'],
            ],
        ]);
    }

    // ---- Quantity tiers -----------------------------------------------------

    public function tiers(Request $request)
    {
        $rows = ProductPriceTier::with('product:id,name,sku')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->orderBy('product_id')
            ->orderBy('min_quantity')
            ->get();

        return response()->json(['success' => true, 'message' => 'Price tiers', 'data' => $rows]);
    }

    public function storeTier(Request $request)
    {
        $data = $this->validateTier($request);
        $data['business_type'] = Setting::activeBusinessType();
        $tier = ProductPriceTier::create($data);

        return response()->json(['success' => true, 'message' => 'Price tier created', 'data' => $tier->load('product:id,name,sku')], 201);
    }

    public function updateTier(Request $request, ProductPriceTier $tier)
    {
        $this->assertInActiveBusiness($tier);

        $tier->update($this->validateTier($request, $tier));

        return response()->json(['success' => true, 'message' => 'Price tier updated', 'data' => $tier->fresh('product:id,name,sku')]);
    }

    public function destroyTier(ProductPriceTier $tier)
    {
        $this->assertInActiveBusiness($tier);

        $tier->delete();

        return response()->json(['success' => true, 'message' => 'Price tier deleted']);
    }

    private function validateTier(Request $request, ?ProductPriceTier $existing = null): array
    {
        $data = $request->validate([
            'product_id' => 'nullable|integer|exists:products,id',
            'price_level' => ['nullable', Rule::in(['retail', 'wholesale', 'dealer', 'distributor', 'all'])],
            'min_quantity' => 'required|numeric|min:0',
            'unit_price' => 'nullable|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'valid_from' => 'nullable|date',
            'valid_to' => 'nullable|date|after_or_equal:valid_from',
            'is_active' => 'sometimes|boolean',
        ]);

        if (($data['unit_price'] ?? null) === null && ($data['discount_percent'] ?? null) === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'unit_price' => 'Provide a unit price or a discount percent for the tier.',
            ]);
        }

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        return $data;
    }

    // ---- Customer price lists ----------------------------------------------

    public function priceLists(Request $request)
    {
        $rows = CustomerPriceList::with('product:id,name,sku', 'customer:id,name')
            // Price lists carry no business_type — ownership is derived from the
            // customer (and product) they belong to.
            ->whereHas('customer', fn ($q) => $q->where(Setting::activeBusinessScope()))
            ->when($request->filled('customer_id'), fn ($q) => $q->where('customer_id', $request->integer('customer_id')))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->orderByDesc('id')
            ->get();

        return response()->json(['success' => true, 'message' => 'Customer price lists', 'data' => $rows]);
    }

    public function storePriceList(Request $request)
    {
        $data = $this->validatePriceList($request);
        $row = CustomerPriceList::create($data);

        return response()->json(['success' => true, 'message' => 'Customer price created', 'data' => $row->load('product:id,name,sku', 'customer:id,name')], 201);
    }

    public function updatePriceList(Request $request, CustomerPriceList $priceList)
    {
        $this->assertPriceListOwnership($priceList);
        $priceList->update($this->validatePriceList($request));

        return response()->json(['success' => true, 'message' => 'Customer price updated', 'data' => $priceList->fresh('product:id,name,sku', 'customer:id,name')]);
    }

    public function destroyPriceList(CustomerPriceList $priceList)
    {
        $this->assertPriceListOwnership($priceList);
        $priceList->delete();

        return response()->json(['success' => true, 'message' => 'Customer price deleted']);
    }

    /**
     * A customer price list row belongs to the business of its customer (and
     * product) — reject cross-vertical access by guessed ID.
     */
    private function assertPriceListOwnership(CustomerPriceList $row): void
    {
        if ($row->customer) {
            $this->assertCustomerInActiveBusiness($row->customer);
        }
        if ($row->product) {
            $this->assertProductInActiveBusiness($row->product);
        }
    }

    private function validatePriceList(Request $request): array
    {
        $data = $request->validate([
            'customer_id' => 'required|integer|exists:customers,id',
            'product_id' => 'nullable|integer|exists:products,id',
            'unit_price' => 'nullable|numeric|min:0',
            'discount_percent' => 'nullable|numeric|min:0|max:100',
            'min_quantity' => 'nullable|numeric|min:0',
            'valid_from' => 'nullable|date',
            'valid_to' => 'nullable|date|after_or_equal:valid_from',
            'is_active' => 'sometimes|boolean',
        ]);

        if (($data['unit_price'] ?? null) === null && ($data['discount_percent'] ?? null) === null) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'unit_price' => 'Provide a unit price or a discount percent.',
            ]);
        }

        $customer = Customer::find($data['customer_id']);
        if ($customer) {
            $this->assertCustomerInActiveBusiness($customer);
        }
        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        return $data;
    }

    // ---- Bulk discounts ----------------------------------------------------

    public function bulkDiscounts(Request $request)
    {
        $rows = BulkDiscount::with('product:id,name,sku')
            ->where(fn ($q) => $q->where('business_type', Setting::activeBusinessType())->orWhereNull('business_type'))
            ->when($request->filled('product_id'), fn ($q) => $q->where('product_id', $request->integer('product_id')))
            ->orderBy('min_quantity')
            ->get();

        return response()->json(['success' => true, 'message' => 'Bulk discounts', 'data' => $rows]);
    }

    public function storeBulkDiscount(Request $request)
    {
        $data = $this->validateBulkDiscount($request);
        $data['business_type'] = Setting::activeBusinessType();
        $row = BulkDiscount::create($data);

        return response()->json(['success' => true, 'message' => 'Bulk discount created', 'data' => $row->load('product:id,name,sku')], 201);
    }

    public function updateBulkDiscount(Request $request, BulkDiscount $bulkDiscount)
    {
        $this->assertInActiveBusiness($bulkDiscount);

        $bulkDiscount->update($this->validateBulkDiscount($request));

        return response()->json(['success' => true, 'message' => 'Bulk discount updated', 'data' => $bulkDiscount->fresh('product:id,name,sku')]);
    }

    public function destroyBulkDiscount(BulkDiscount $bulkDiscount)
    {
        $this->assertInActiveBusiness($bulkDiscount);

        $bulkDiscount->delete();

        return response()->json(['success' => true, 'message' => 'Bulk discount deleted']);
    }

    private function validateBulkDiscount(Request $request): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'product_id' => 'nullable|integer|exists:products,id',
            'min_quantity' => 'required|numeric|min:0',
            'discount_percent' => 'required|numeric|min:0|max:100',
            'valid_from' => 'nullable|date',
            'valid_to' => 'nullable|date|after_or_equal:valid_from',
            'is_active' => 'sometimes|boolean',
        ]);

        if (! empty($data['product_id'])) {
            $this->assertProductIdInActiveBusiness((int) $data['product_id']);
        }

        return $data;
    }

    // ---- Preview -----------------------------------------------------------

    /**
     * Resolve the price for a customer / product / quantity and explain which
     * rule produced it (customer price list → tier → bulk discount → level).
     */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'product_id' => 'required|integer|exists:products,id',
            'quantity' => 'nullable|numeric|min:0',
            'date' => 'nullable|date',
        ]);

        $customer = ! empty($data['customer_id']) ? Customer::find($data['customer_id']) : null;
        $product = Product::findOrFail($data['product_id']);
        if ($customer) {
            $this->assertCustomerInActiveBusiness($customer);
        }
        $this->assertProductInActiveBusiness($product);
        $date = ! empty($data['date']) ? \Carbon\Carbon::parse($data['date']) : null;

        $result = $this->pricing->resolve($customer, $product, (float) ($data['quantity'] ?? 1), $date);

        return response()->json(['success' => true, 'message' => 'Price preview', 'data' => $result]);
    }
}
