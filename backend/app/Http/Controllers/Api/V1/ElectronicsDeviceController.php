<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ProductSerial;
use App\Models\Purchase;
use App\Models\RepairJob;
use App\Models\Setting;
use App\Models\Warranty;
use App\Services\Electronics\DeviceLifecycleService;
use App\Services\Electronics\ImeiValidator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Device tracking: IMEI lookup, activation, used / refurbished inventory,
 * customer device history and supplier warranty.
 */
class ElectronicsDeviceController extends Controller
{
    use GuardsBusinessType;

    public function __construct(private readonly DeviceLifecycleService $lifecycle)
    {
    }

    /**
     * Look a device up by IMEI (either slot) or serial number, returning the
     * device, its owner, active warranty and open repairs.
     */
    public function lookup(Request $request)
    {
        $data = $request->validate([
            'query' => 'required|string|max:80',
        ]);
        $term = trim($data['query']);

        $serial = ProductSerial::with('product:id,name,sku,business_type', 'deviceModel:id,name', 'customer:id,name,phone')
            ->where(function ($q) use ($term) {
                $q->where('serial_number', $term)
                  ->orWhere('imei1', $term)
                  ->orWhere('imei2', $term);
            })
            ->whereHas('product', Setting::activeBusinessScope())
            ->first();

        if (! $serial) {
            return response()->json([
                'success' => true,
                'message' => 'No device found for that IMEI / serial.',
                'data' => null,
            ]);
        }

        $warranty = Warranty::where('serial_id', $serial->id)->latest()->first();
        $repairs = RepairJob::where('serial_id', $serial->id)
            ->orderByDesc('created_at')->limit(20)
            ->get(['id', 'job_number', 'status', 'issue_description', 'created_at']);
        $events = $serial->events()->limit(50)->get();

        return response()->json([
            'success' => true,
            'message' => 'Device retrieved',
            'data' => [
                'serial' => $this->present($serial),
                'warranty' => $warranty ? [
                    'id' => $warranty->id,
                    'status' => $warranty->status,
                    'start_date' => $warranty->start_date?->toDateString(),
                    'end_date' => $warranty->end_date?->toDateString(),
                    'warranty_period_months' => $warranty->warranty_period_months,
                ] : null,
                'repairs' => $repairs,
                'events' => $events,
            ],
        ]);
    }

    /**
     * Lifecycle timeline of a device.
     */
    public function events(ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);

        return response()->json([
            'success' => true,
            'message' => 'Device history retrieved',
            'data' => [
                'serial' => $this->present($serial->load('product:id,name,sku', 'deviceModel:id,name', 'customer:id,name,phone')),
                'events' => $serial->events()->with('user:id,name')->limit(200)->get(),
            ],
        ]);
    }

    /**
     * Activate a sold device (first power-on / activation code).
     */
    public function activate(Request $request, ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);
        $data = $request->validate([
            'activation_code' => 'nullable|string|max:40',
        ]);

        if ($serial->activated_at) {
            return response()->json([
                'success' => false,
                'message' => 'This device is already activated.',
            ], 409);
        }

        $serial->update([
            'activated_at' => now(),
            'activation_code' => $data['activation_code'] ?? $serial->activation_code ?? strtoupper('ACT-'.$serial->id.'-'.substr(md5((string) now()->timestamp), 0, 6)),
        ]);

        $this->lifecycle->record(
            $serial,
            'activation',
            'Device activated',
            ['activation_code' => $serial->activation_code],
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Device activated',
            'data' => $this->present($serial->fresh()),
        ]);
    }

    /**
     * Update a device's condition (new / used / refurbished) and grade.
     */
    public function updateCondition(Request $request, ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);
        $data = $request->validate([
            'condition' => ['required', Rule::in(ProductSerial::CONDITIONS)],
            'grade' => 'nullable|string|max:10',
            'notes' => 'nullable|string|max:2000',
        ]);

        $previous = $serial->condition;
        $serial->update([
            'condition' => $data['condition'],
            'grade' => $data['grade'] ?? $serial->grade,
            'notes' => $data['notes'] ?? $serial->notes,
        ]);

        $this->lifecycle->record(
            $serial,
            'condition_changed',
            'Condition changed from '.$previous.' to '.$data['condition'],
            ['from' => $previous, 'to' => $data['condition']],
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Device condition updated',
            'data' => $this->present($serial->fresh()),
        ]);
    }

    /**
     * Mark a device as refurbished (optionally setting its grade/notes).
     */
    public function refurbish(Request $request, ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);
        $data = $request->validate([
            'grade' => 'nullable|string|max:10',
            'notes' => 'nullable|string|max:2000',
            'cost_price' => 'nullable|numeric|min:0',
        ]);

        $serial->update(array_filter([
            'condition' => ProductSerial::CONDITION_REFURBISHED,
            'grade' => $data['grade'] ?? null,
            'notes' => $data['notes'] ?? null,
            'cost_price' => $data['cost_price'] ?? null,
        ], fn ($v) => $v !== null) + ['condition' => ProductSerial::CONDITION_REFURBISHED]);

        $this->lifecycle->record($serial, 'refurbished', 'Device marked refurbished', ['grade' => $serial->grade], $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => 'Device marked refurbished',
            'data' => $this->present($serial->fresh()),
        ]);
    }

    /**
     * Used / refurbished inventory (serialised devices in stock).
     */
    public function usedDevices(Request $request)
    {
        $query = ProductSerial::with('product:id,name,sku', 'deviceModel:id,name')
            ->whereHas('product', Setting::activeBusinessScope())
            ->whereIn('condition', [ProductSerial::CONDITION_USED, ProductSerial::CONDITION_REFURBISHED]);

        if ($request->filled('condition')) {
            $query->where('condition', $request->input('condition'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }
        if ($request->filled('search')) {
            $term = $request->input('search');
            $query->where(function ($q) use ($term) {
                $q->where('serial_number', 'like', "%{$term}%")
                  ->orWhere('imei1', 'like', "%{$term}%")
                  ->orWhere('imei2', 'like', "%{$term}%")
                  ->orWhereHas('product', fn ($p) => $p->where('name', 'like', "%{$term}%"));
            });
        }

        return response()->json([
            'success' => true,
            'message' => 'Used devices retrieved',
            'data' => $query->latest()->limit(300)->get()->map(fn ($s) => $this->present($s))->values(),
        ]);
    }

    /**
     * A customer's device history — every device currently owned by the customer
     * plus devices they have previously traded in.
     */
    public function customerDevices(Request $request, Customer $customer)
    {
        $this->assertCustomerInActiveBusiness($customer);

        $serials = ProductSerial::with('product:id,name,sku', 'deviceModel:id,name')
            ->whereHas('product', Setting::activeBusinessScope())
            ->where('customer_id', $customer->id)
            ->orderByDesc('updated_at')
            ->get();

        $tradeIns = \App\Models\TradeIn::where('customer_id', $customer->id)
            ->orderByDesc('created_at')->limit(50)->get();
        $repairs = RepairJob::where('customer_id', $customer->id)
            ->orderByDesc('created_at')->limit(50)->get(['id', 'job_number', 'status', 'device_brand', 'device_model', 'created_at']);

        return response()->json([
            'success' => true,
            'message' => 'Customer devices retrieved',
            'data' => [
                'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone],
                'devices' => $serials->map(fn ($s) => $this->present($s))->values(),
                'trade_ins' => $tradeIns,
                'repairs' => $repairs,
            ],
        ]);
    }

    /**
     * Look up customer devices by phone (counter lookup without needing the id).
     */
    public function customerDevicesByPhone(Request $request)
    {
        $data = $request->validate(['phone' => 'required|string|max:30']);

        $customers = Customer::where('phone', $data['phone'])->get();
        $serialIds = ProductSerial::whereIn('customer_id', $customers->pluck('id'))->pluck('id');

        $serials = ProductSerial::with('product:id,name,sku', 'deviceModel:id,name')
            ->whereHas('product', Setting::activeBusinessScope())
            ->whereIn('id', $serialIds)
            ->orderByDesc('updated_at')
            ->get();

        return response()->json([
            'success' => true,
            'message' => 'Customer devices retrieved',
            'data' => [
                'customers' => $customers->map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'phone' => $c->phone])->values(),
                'devices' => $serials->map(fn ($s) => $this->present($s))->values(),
            ],
        ]);
    }

    /**
     * Record / update supplier warranty coverage for a device.
     */
    public function supplierWarranty(Request $request, ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);
        $data = $request->validate([
            'supplier_id' => 'nullable|integer|exists:suppliers,id',
            'supplier_warranty_months' => 'required|integer|min:0|max:120',
            'supplier_warranty_end' => 'nullable|date',
        ]);

        $end = $data['supplier_warranty_end']
            ?? now()->addMonths((int) $data['supplier_warranty_months'])->toDateString();

        $serial->update([
            'supplier_id' => $data['supplier_id'] ?? $serial->supplier_id,
            'supplier_warranty_months' => (int) $data['supplier_warranty_months'],
            'supplier_warranty_end' => $end,
        ]);

        $this->lifecycle->record(
            $serial,
            'supplier_warranty',
            'Supplier warranty recorded',
            ['months' => $serial->supplier_warranty_months, 'end' => $end],
            $request->user()?->id
        );

        return response()->json([
            'success' => true,
            'message' => 'Supplier warranty updated',
            'data' => $this->present($serial->fresh()),
        ]);
    }

    /**
     * Scrap / write off a device.
     */
    public function scrap(Request $request, ProductSerial $serial)
    {
        $this->assertProductInActiveBusiness($serial->product);
        $data = $request->validate(['reason' => 'nullable|string|max:500']);

        $serial->update(['status' => ProductSerial::SCRAPPED, 'final_status' => 'scrapped']);
        $this->lifecycle->record($serial, 'scrapped', $data['reason'] ?? 'Device scrapped', [], $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => 'Device scrapped',
            'data' => $this->present($serial->fresh()),
        ]);
    }

    /**
     * Receive serialised devices against a purchase: links each serial to the
     * purchase + supplier, validates IMEI (when supplied), increments stock and
     * writes the purchase → registration lifecycle events.
     */
    public function receivePurchaseSerials(Request $request, Purchase $purchase)
    {
        $data = $request->validate([
            'items' => 'required|array|min:1|max:500',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.serial_number' => 'required|string|max:80',
            'items.*.imei1' => 'nullable|string|max:20',
            'items.*.imei2' => 'nullable|string|max:20',
            'items.*.cost_price' => 'nullable|numeric|min:0',
            'items.*.condition' => ['nullable', Rule::in(ProductSerial::CONDITIONS)],
            'items.*.supplier_warranty_months' => 'nullable|integer|min:0|max:120',
        ]);

        $created = 0;
        $errors = [];
        $userId = $request->user()?->id;

        foreach ($data['items'] as $item) {
            $this->assertProductIdInActiveBusiness((int) $item['product_id']);
            $serialNumber = trim((string) $item['serial_number']);
            if (ProductSerial::where('serial_number', $serialNumber)->exists()) {
                $errors[] = "Serial {$serialNumber} already exists";
                continue;
            }

            $imei1 = ImeiValidator::normalize($item['imei1'] ?? null);
            $imei2 = ImeiValidator::normalize($item['imei2'] ?? null);
            $imeiError = null;
            foreach (['imei1' => $imei1, 'imei2' => $imei2] as $field => $imei) {
                if ($imei === null) {
                    continue;
                }
                if (! ImeiValidator::isValid($imei)) {
                    $imeiError = "Serial {$serialNumber}: invalid IMEI {$field}";
                    break;
                }
                if (ProductSerial::where('imei1', $imei)->orWhere('imei2', $imei)->exists()) {
                    $imeiError = "Serial {$serialNumber}: IMEI {$field} already registered";
                    break;
                }
            }
            if ($imeiError) {
                $errors[] = $imeiError;
                continue;
            }
            if ($imei1 !== null && $imei2 !== null && $imei1 === $imei2) {
                $errors[] = "Serial {$serialNumber}: IMEI 2 must differ from IMEI 1";
                continue;
            }

            DB::transaction(function () use ($item, $serialNumber, $imei1, $imei2, $purchase, $userId) {
                $serial = ProductSerial::create([
                    'product_id' => $item['product_id'],
                    'serial_number' => $serialNumber,
                    'imei1' => $imei1,
                    'imei2' => $imei2,
                    'supplier_id' => $purchase->supplier_id,
                    'purchase_id' => $purchase->id,
                    'status' => ProductSerial::IN_STOCK,
                    'condition' => $item['condition'] ?? ProductSerial::CONDITION_NEW,
                    'acquisition_type' => 'purchase',
                    'cost_price' => $item['cost_price'] ?? null,
                    'supplier_warranty_months' => $item['supplier_warranty_months'] ?? null,
                    'supplier_warranty_end' => ! empty($item['supplier_warranty_months'])
                        ? now()->addMonths((int) $item['supplier_warranty_months'])->toDateString()
                        : null,
                ]);

                $this->lifecycle->record(
                    $serial,
                    'purchased',
                    'Received on purchase '.($purchase->invoice_number ?? $purchase->reference ?? $purchase->id),
                    ['purchase_id' => $purchase->id, 'supplier_id' => $purchase->supplier_id],
                    $userId
                );
                $this->lifecycle->record($serial, 'registered', 'Device registered from purchase', [], $userId);
            });

            $product = \App\Models\Product::find($item['product_id']);
            if ($product) {
                $product->adjustStock(1, 'purchase', 'Serial received on purchase '.$purchase->id, $userId, $request->user()?->branch_id);
            }
            $created++;
        }

        return response()->json([
            'success' => $created > 0,
            'message' => "{$created} serial(s) received".(count($errors) ? ', '.count($errors).' skipped' : ''),
            'data' => ['created' => $created, 'errors' => array_slice($errors, 0, 50)],
        ], $created > 0 ? 201 : 422);
    }

    private function present(ProductSerial $s): array
    {
        return [
            'id' => $s->id,
            'product_id' => $s->product_id,
            'product' => $s->relationLoaded('product') && $s->product ? ['id' => $s->product->id, 'name' => $s->product->name, 'sku' => $s->product->sku] : null,
            'device_model' => $s->relationLoaded('deviceModel') && $s->deviceModel ? ['id' => $s->deviceModel->id, 'name' => $s->deviceModel->name] : null,
            'customer' => $s->relationLoaded('customer') && $s->customer ? ['id' => $s->customer->id, 'name' => $s->customer->name, 'phone' => $s->customer->phone] : null,
            'serial_number' => $s->serial_number,
            'imei1' => $s->imei1,
            'imei2' => $s->imei2,
            'status' => $s->status,
            'condition' => $s->condition,
            'grade' => $s->grade,
            'acquisition_type' => $s->acquisition_type,
            'cost_price' => $s->cost_price !== null ? (float) $s->cost_price : null,
            'supplier_warranty_months' => $s->supplier_warranty_months,
            'supplier_warranty_end' => $s->supplier_warranty_end?->toDateString(),
            'activated_at' => $s->activated_at?->toDateTimeString(),
            'activation_code' => $s->activation_code,
            'final_status' => $s->final_status,
            'notes' => $s->notes,
            'created_at' => $s->created_at,
        ];
    }
}
