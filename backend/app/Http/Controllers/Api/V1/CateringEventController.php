<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Concerns\HandlesBulkActions;
use App\Http\Controllers\Controller;
use App\Models\CateringEvent;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\Product;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CateringEventController extends Controller
{
    use GuardsBusinessType;
    use HandlesBulkActions;

    public function index(Request $request)
    {
        $per = min(max((int) $request->input('per_page', 20), 1), 100);

        $paginator = CateringEvent::when(\Illuminate\Support\Facades\Schema::hasColumn('catering_events', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->latest()
            ->paginate($per)
            ->withQueryString();

        return response()->json([
            'success' => true,
            'message' => 'Catering events retrieved successfully',
            'data' => [
                'items' => collect($paginator->items())->map(fn ($e) => $this->present($e)),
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
     * Live, database-driven dashboard figures for the Catering vertical.
     *
     * Every number is a real query on catering_events (and the derived revenue),
     * scoped to the active business type. No placeholders — fields the schema
     * cannot yet answer are omitted rather than faked.
     */
    public function stats(Request $request)
    {
        $hasScope = \Illuminate\Support\Facades\Schema::hasColumn('catering_events', 'business_type');
        $base = CateringEvent::query()
            ->when($hasScope, fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()));

        $today = now()->toDateString();

        $byStatus = (clone $base)->select('status', \Illuminate\Support\Facades\DB::raw('COUNT(*) as c'))
            ->groupBy('status')->pluck('c', 'status');

        $financial = (clone $base)
            ->selectRaw('COALESCE(SUM(total),0) as gross_total, COALESCE(SUM(advance_paid),0) as advances, COALESCE(SUM(total - advance_paid),0) as outstanding')
            ->first();

        // Recognised revenue: only booked/past events count towards income.
        $monthly = (clone $base)
            ->whereIn('status', ['confirmed', 'in_preparation', 'completed'])
            ->selectRaw("DATE_FORMAT(event_date, '%Y-%m') as ym, SUM(total) as revenue")
            ->groupBy('ym')->orderBy('ym')->get();

        return response()->json([
            'success' => true,
            'data' => [
                'total_events' => (clone $base)->count(),
                'today_events' => (clone $base)->whereDate('event_date', $today)->count(),
                'upcoming_events' => (clone $base)->where('event_date', '>=', $today)
                    ->whereNotIn('status', ['completed', 'cancelled'])->count(),
                'pending_enquiries' => (clone $base)->whereIn('status', ['inquiry', 'quotation'])->count(),
                'confirmed_bookings' => (clone $base)->whereIn('status', ['confirmed', 'in_preparation'])->count(),
                'completed_events' => (clone $base)->where('status', 'completed')->count(),
                'total_customers' => (clone $base)->distinct('client_name')->count('client_name'),
                'gross_total' => round((float) $financial->gross_total, 2),
                'advances' => round((float) $financial->advances, 2),
                'outstanding' => round((float) $financial->outstanding, 2),
                'monthly_revenue' => $monthly->map(fn ($m) => ['month' => $m->ym, 'revenue' => (float) $m->revenue])->values(),
                'status_distribution' => collect(CateringEvent::STATUSES)
                    ->map(fn ($s) => ['status' => $s, 'count' => (int) ($byStatus[$s] ?? 0)])
                    ->filter(fn ($s) => $s['count'] > 0)->values(),
                'upcoming_events_list' => (clone $base)
                    ->where('event_date', '>=', $today)
                    ->whereNotIn('status', ['completed', 'cancelled'])
                    ->orderBy('event_date')->limit(6)
                    ->get()->map(fn ($e) => $this->present($e))->values(),
            ],
        ]);
    }

    /**
     * Advisory date/venue capacity check for a proposed event.
     *
     * Soft warning — it does not block a booking; it surfaces the overlap so a
     * staff member can confirm it. A same-date, same-venue, non-cancelled event
     * (other than the one being edited) is a conflict; guests over the event's
     * own capacity, or a combined guest count over the venue's implied capacity
     * (the largest capacity ever booked at that venue), is a warning.
     */
    public function availability(Request $request)
    {
        $data = $request->validate([
            'event_date' => 'required|date',
            'venue' => 'nullable|string|max:200',
            'guests' => 'nullable|integer|min:0',
            'capacity' => 'nullable|integer|min:0',
            'exclude_id' => 'nullable|integer|exists:catering_events,id',
        ]);

        $meta = $this->conflictMetaFrom(
            $data['event_date'],
            $data['venue'] ?? null,
            (int) ($data['guests'] ?? 0),
            (int) ($data['capacity'] ?? 0),
            ! empty($data['exclude_id']) ? (int) $data['exclude_id'] : null,
        );

        return response()->json([
            'success' => true,
            'message' => 'Availability check complete',
            'data' => [
                'conflicts' => $meta['conflicts'],
                'warnings' => $meta['warnings'],
                'has_conflicts' => ! empty($meta['conflicts']),
            ],
        ]);
    }

    /**
     * Raw-material shortage surfacing for upcoming events.
     *
     * Aggregates every upcoming (not completed/cancelled) event's menu lines by
     * product and compares the required quantity against the product's available
     * stock at the branch. A product whose required quantity exceeds availability
     * is listed with its shortfall and the events that need it.
     */
    public function shortages(Request $request)
    {
        $branchId = (int) ($request->input('branch_id') ?? $request->user()->branch_id);
        $today = now()->toDateString();

        $events = CateringEvent::query()
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('catering_events', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()))
            ->where('event_date', '>=', $today)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->whereNotNull('menu')
            ->get(['id', 'title', 'event_date', 'menu']);

        $required = [];
        $refs = [];
        foreach ($events as $e) {
            foreach ((array) $e->menu as $item) {
                $pid = (int) ($item['product_id'] ?? 0);
                if (! $pid) {
                    continue;
                }
                $qty = (int) ($item['quantity'] ?? 0);
                if ($qty < 1) {
                    continue;
                }
                $required[$pid] = ($required[$pid] ?? 0) + $qty;
                $refs[$pid][] = [
                    'event_id' => $e->id,
                    'title' => $e->title,
                    'event_date' => $e->event_date?->toDateString(),
                    'quantity' => $qty,
                ];
            }
        }

        if (empty($required)) {
            return response()->json([
                'success' => true,
                'data' => ['items' => [], 'meta' => ['total' => 0, 'sum_short' => 0]],
            ]);
        }

        $products = Product::whereIn('id', array_keys($required))->get()->keyBy('id');

        // Stock already reserved by events OUTSIDE this upcoming set is not
        // available to these events.
        $reservedElsewhere = \App\Models\CateringEventReservation::where('status', 'reserved')
            ->whereNotIn('catering_event_id', $events->pluck('id'))
            ->selectRaw('product_id, SUM(quantity) as qty')
            ->groupBy('product_id')
            ->pluck('qty', 'product_id')
            ->map(fn ($v) => (float) $v)
            ->all();

        $items = [];
        foreach ($required as $pid => $qty) {
            $product = $products->get($pid);
            if (! $product) {
                continue;
            }
            $available = $product->availableAt($branchId) - (float) ($reservedElsewhere[$pid] ?? 0);
            $short = max(0, $qty - $available);
            if ($short <= 0) {
                continue;
            }
            $items[] = [
                'product_id' => $pid,
                'product_name' => $product->name,
                'sku' => $product->sku,
                'unit' => $product->unit,
                'required' => $qty,
                'available' => $available,
                'short' => $short,
                'events' => $refs[$pid],
            ];
        }

        usort($items, fn ($a, $b) => $b['short'] <=> $a['short']);

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $items,
                'meta' => [
                    'total' => count($items),
                    'sum_short' => array_sum(array_column($items, 'short')),
                ],
            ],
        ]);
    }

    public function show(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        return response()->json([
            'success' => true,
            'message' => 'Catering event retrieved successfully',
            'data' => $this->present($cateringEvent),
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateEvent($request);
        $this->assertMenuProductsActive($data['menu'] ?? []);
        $data['menu'] = $this->snapshotMenuNames($data['menu'] ?? []);
        $data['total'] = $this->resolveTotal($data);
        $data['advance_paid'] = $this->clampAdvance($data['total'], $data['advance_paid'] ?? 0);
        if (\Illuminate\Support\Facades\Schema::hasColumn('catering_events', 'business_type')) {
            $data['business_type'] = \App\Models\Setting::activeBusinessType();
        }

        $event = CateringEvent::create($data);

        app(\App\Services\CateringCostingService::class)->snapshot($event, $request->user()?->id, 'Initial quotation');

        return response()->json([
            'success' => true,
            'message' => 'Catering event created successfully',
            'data' => array_merge($this->present($event), $this->conflictMeta($event)),
        ], 201);
    }

    public function update(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $data = $this->validateEvent($request);
        $this->assertMenuProductsActive($data['menu'] ?? []);
        $data['menu'] = $this->snapshotMenuNames($data['menu'] ?? []);
        $data['total'] = $this->resolveTotal($data);
        $data['advance_paid'] = $this->clampAdvance($data['total'], $data['advance_paid'] ?? 0);

        // Quote-relevant changes get a new immutable quotation version, so the
        // previous guest count / menu / pricing remains in history.
        $before = $cateringEvent->only([
            'guests', 'menu', 'pricing_mode', 'per_head_rate', 'package_price', 'discount', 'extra_items', 'total',
        ]);

        $cateringEvent->update($data);
        $cateringEvent->refresh();

        $after = $cateringEvent->only([
            'guests', 'menu', 'pricing_mode', 'per_head_rate', 'package_price', 'discount', 'extra_items', 'total',
        ]);

        if ($before != $after) {
            app(\App\Services\CateringCostingService::class)->snapshot($cateringEvent, $request->user()?->id, 'Event updated');
        }

        return response()->json([
            'success' => true,
            'message' => 'Catering event updated successfully',
            'data' => array_merge($this->present($cateringEvent->fresh()), $this->conflictMeta($cateringEvent->fresh())),
        ]);
    }

    /**
     * Complete an event: stamp completion and deduct menu stock exactly once.
     * Idempotent — a second call is a no-op for stock.
     */
    public function complete(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        if ($cateringEvent->status === 'cancelled') {
            throw ValidationException::withMessages(['status' => 'A cancelled event cannot be completed.']);
        }

        // Deduct first: if stock is insufficient the completion is refused and
        // the event status stays unchanged.
        $deducted = app(CateringProductionController::class)->deductEventStock($cateringEvent->fresh(), $request->user()?->id);

        $cateringEvent->update([
            'status' => 'completed',
            'completed_at' => $cateringEvent->completed_at ?? now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => $deducted ? 'Event completed and stock deducted' : 'Event completed',
            'data' => $this->present($cateringEvent->fresh()),
        ]);
    }

    /**
     * Customer event history — every event for a customer (by linked id, or by
     * client name/phone when the event was not linked to a customer record).
     */
    public function history(Request $request)
    {
        $data = $request->validate([
            'customer_id' => 'nullable|integer|exists:customers,id',
            'client_name' => 'nullable|string|max:150',
        ]);

        $query = CateringEvent::query()
            ->when(\Illuminate\Support\Facades\Schema::hasColumn('catering_events', 'business_type'),
                fn ($q) => $q->where(\App\Models\Setting::activeBusinessScope()));

        if (! empty($data['customer_id'])) {
            $customer = \App\Models\Customer::findOrFail($data['customer_id']);
            $query->where(function ($q) use ($customer) {
                $q->where('customer_id', $customer->id)->orWhere('client_name', $customer->name);
            });
        } elseif (! empty($data['client_name'])) {
            $query->where('client_name', $data['client_name']);
        } else {
            throw ValidationException::withMessages(['customer_id' => 'Provide a customer_id or client_name.']);
        }

        $events = $query->orderByDesc('event_date')->get();

        return response()->json([
            'success' => true,
            'data' => [
                'items' => $events->map(fn ($e) => $this->present($e))->values(),
                'total_events' => $events->count(),
                'lifetime_value' => round((float) $events->sum('total'), 2),
                'total_paid' => round((float) $events->sum('advance_paid'), 2),
            ],
        ]);
    }

    public function destroy(CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        $cateringEvent->delete();

        return response()->json([
            'success' => true,
            'message' => 'Catering event deleted successfully',
        ]);
    }

    /**
     * Bulk catering-event actions (admin, module-gated), scoped to the active
     * business type. Supported: delete (completed events are skipped — they are
     * financial history), set-status, edit (status / venue / guests).
     */
    public function bulk(Request $request)
    {
        return $this->bulkAction($request, CateringEvent::query(), [
            'delete' => function (Collection $rows) {
                $deleted = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status === 'completed') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->delete();
                    $deleted++;
                }

                return ['processed' => $deleted, 'skipped' => $skipped];
            },
            'set-status' => function (Collection $rows) use ($request) {
                $data = $request->validate([
                    'status' => ['required', Rule::in(CateringEvent::STATUSES)],
                ]);
                $updated = 0;
                $skipped = [];
                foreach ($rows as $row) {
                    if ($row->status === 'completed') {
                        $skipped[] = $row->id;
                        continue;
                    }
                    $row->update(['status' => $data['status']]);
                    $updated++;
                }

                return ['processed' => $updated, 'skipped' => $skipped];
            },
            'edit' => fn (Collection $rows) => $this->bulkEditAction($request, $rows, [
                'venue' => ['type' => 'string'],
                'guests' => ['type' => 'number'],
                'status' => ['type' => 'string'],
            ]),
        ], 'catering events');
    }

    /**
     * Record an advance payment (never exceeds the event total).
     */
    public function advance(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        // A terminal event (completed/cancelled) can no longer take an advance.
        if (in_array($cateringEvent->status, ['completed', 'cancelled'], true)) {
            throw ValidationException::withMessages([
                'status' => "Cannot record an advance on a {$cateringEvent->status} event.",
            ]);
        }

        $data = $request->validate([
            'amount' => 'required|numeric|gt:0',
        ]);

        $newPaid = min((float) $cateringEvent->total, (float) $cateringEvent->advance_paid + (float) $data['amount']);
        $cateringEvent->update(['advance_paid' => $newPaid]);

        // Keep the payment ledger in sync (advance_paid stays capped at total;
        // the ledger row records the full amount actually received).
        \App\Models\CateringPayment::create([
            'catering_event_id' => $cateringEvent->id,
            'amount' => round((float) $data['amount'], 2),
            'method' => 'cash',
            'receipt_no' => $this->receiptNo(),
            'paid_at' => now(),
            'created_by' => $request->user()->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Advance payment recorded',
            'data' => $this->present($cateringEvent->fresh()),
        ]);
    }

    /**
     * Convert a catering event into a POS order (sale) from its menu.
     */
    public function convert(Request $request, CateringEvent $cateringEvent)
    {
        $this->assertInActiveBusiness($cateringEvent);

        // Idempotent: an already-converted event returns its existing order and
        // never deducts stock a second time.
        if ($cateringEvent->converted_order_id) {
            $existing = PosOrder::with('items')->find($cateringEvent->converted_order_id);
            if ($existing) {
                return response()->json([
                    'success' => true,
                    'message' => 'Event already converted to an order',
                    'data' => $existing,
                ]);
            }
        }

        $data = $request->validate([
            'payment_method' => 'nullable|in:card,cash,mobile,credit,partial',
            'branch_id' => 'nullable|integer|exists:branches,id',
        ]);

        $menu = $cateringEvent->menu ?? [];
        if (empty($menu)) {
            throw ValidationException::withMessages(['menu' => 'This event has no menu items to convert.']);
        }

        $user = $request->user();
        $branchId = $data['branch_id'] ?? $user->branch_id;

        // Concurrency-safe invoice number (row-locked sequence) + bounded retry
        // on collision — see InvoiceNumberService.
        $order = app(\App\Services\InvoiceNumberService::class)->withRetry(
            function (callable $allocateNumber) use ($cateringEvent, $menu, $user, $branchId, $data) {
                return DB::transaction(function () use ($cateringEvent, $menu, $user, $branchId, $data, $allocateNumber) {
            $orderNumber = $allocateNumber(); // allocated inside the transaction (no burn on rollback)
            $subtotal = 0.0;
            $lines = [];

            foreach ($menu as $item) {
                $product = Product::find($item['product_id'] ?? null);
                if (! $product || ! $product->is_active) {
                    $name = $item['name'] ?? ($product?->name ?? "Product #".($item['product_id'] ?? '?'));
                    throw ValidationException::withMessages([
                        'menu' => "{$name} is no longer available. Edit the event menu to remove it.",
                    ]);
                }
                // Ownership: a converted order can only use the active business's products.
                $this->assertProductInActiveBusiness($product);

                $qty = (int) ($item['quantity'] ?? 1);
                if ($qty < 1) {
                    throw ValidationException::withMessages(['menu' => "Invalid quantity for {$product->name}."]);
                }
                if ($product->availableAt($branchId) < $qty) {
                    throw ValidationException::withMessages(['menu' => "Insufficient stock for {$product->name}."]);
                }

                $unit = isset($item['unit_price']) ? (float) $item['unit_price'] : (float) $product->selling_price;
                $line = round($unit * $qty, 2);
                $subtotal += $line;
                $lines[] = ['product' => $product, 'qty' => $qty, 'unit' => $unit, 'line' => $line];
            }

            $taxRate = Setting::taxRate();
            $tax = round($subtotal * $taxRate, 2);
            $total = round($subtotal + $tax, 2);
            $advance = (float) $cateringEvent->advance_paid;
            $paid = max(0, $total - $advance);

            $order = PosOrder::create([
                'order_number' => $orderNumber,
                'user_id' => $user->id,
                'customer_id' => null,
                'branch_id' => $branchId,
                ...(\Illuminate\Support\Facades\Schema::hasColumn('pos_orders', 'business_type') ? ['business_type' => \App\Models\Setting::activeBusinessType()] : []),
                'subtotal' => $subtotal,
                'tax' => $tax,
                'discount_amount' => 0,
                'total' => $total,
                'paid_amount' => $paid,
                'credit_amount' => 0,
                'payment_method' => $data['payment_method'] ?? 'cash',
                'currency' => Setting::value('currency', 'PKR'),
                'status' => 'paid',
            ]);

            foreach ($lines as $line) {
                PosOrderItem::create([
                    'pos_order_id' => $order->id,
                    'product_id' => $line['product']->id,
                    'product_name' => $line['product']->name,
                    'unit_price' => $line['unit'],
                    'quantity' => $line['qty'],
                    'line_total' => $line['line'],
                ]);

                $line['product']->tracksStock()
                    ? $line['product']->adjustStock(-$line['qty'], 'sale', 'Catering event', $user->id, $branchId)
                    : null;
            }

            $cateringEvent->update([
                'status' => 'confirmed',
                'converted_order_id' => $order->id,
                // Stock was deducted above — stamp it so completion / reservation
                // consumption never deducts the same event twice.
                'stock_deducted_at' => now(),
            ]);

            return $order->load('items');
                });
            }
        );

        return response()->json([
            'success' => true,
            'message' => 'Catering event converted to order',
            'data' => $order,
        ], 201);
    }

    /**
     * The stored event total.
     *
     * The client may omit `total` (or send null) and let the server derive it.
     * Order of precedence:
     *   1. An explicit non-empty `total` from the request (authoritative).
     *   2. The menu line items: sum of unit_price × quantity (selling_price
     *      fallback when a line omits unit_price, matching the sale conversion).
     *   3. The pricing model (per-head × pax, or flat package) + extras − discount.
     * Without this, Eloquent would insert NULL into a NOT NULL column.
     */
    private function resolveTotal(array $data): float
    {
        if (array_key_exists('total', $data) && $data['total'] !== null && $data['total'] !== '') {
            return (float) $data['total'];
        }

        // When a pricing model (per-head × pax, or a flat package) is explicitly
        // chosen it is the primary quote — the menu is just the dishes under that
        // rate. Otherwise fall back to the menu lines, then to the pricing base.
        if (! empty($data['pricing_mode'])) {
            return (new CateringEvent($data))->computedTotal();
        }

        $menu = $data['menu'] ?? [];
        if (! empty($menu)) {
            $ids = array_values(array_filter(array_map(
                fn ($i) => $i['product_id'] ?? null, $menu
            )));
            $prices = \App\Models\Product::whereIn('id', $ids)->pluck('selling_price', 'id');

            $menuTotal = 0.0;
            foreach ($menu as $item) {
                $unit = isset($item['unit_price']) && $item['unit_price'] !== null
                    ? (float) $item['unit_price']
                    : (float) ($prices[$item['product_id']] ?? 0);
                $menuTotal += $unit * (int) ($item['quantity'] ?? 0);
            }

            if ($menuTotal > 0) {
                return round($menuTotal, 2);
            }
        }

        return (new CateringEvent($data))->computedTotal();
    }

    private function validateEvent(Request $request): array
    {
        return $request->validate([
            'title' => 'required|string|max:200',
            'client_name' => 'required|string|max:150',
            'client_phone' => 'nullable|string|max:40',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'venue_id' => 'nullable|integer|exists:catering_venues,id',
            'package_id' => 'nullable|integer|exists:catering_packages,id',
            'event_date' => 'required|date',
            'venue' => 'nullable|string|max:200',
            'guests' => 'nullable|integer|min:0',
            'menu' => 'nullable|array',
            'menu.*.product_id' => 'required|exists:products,id',
            'menu.*.quantity' => 'required|integer|min:1',
            'menu.*.unit_price' => 'nullable|numeric|min:0',
            'total' => 'nullable|numeric|min:0',
            'advance_paid' => 'nullable|numeric|min:0',
            'status' => ['nullable', Rule::in(CateringEvent::STATUSES)],
            // Pricing model (per-head × pax, or a flat package) + extras − discount.
            'pricing_mode' => ['nullable', Rule::in(CateringEvent::PRICING_MODES)],
            'per_head_rate' => 'nullable|numeric|min:0',
            'package_price' => 'nullable|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            'extra_items' => 'nullable|array',
            'extra_items.*.description' => 'nullable|string|max:255',
            'extra_items.*.amount' => 'required|numeric|min:0',
            'event_type' => ['nullable', Rule::in(CateringEvent::EVENT_TYPES)],
            'event_time' => 'nullable|date_format:H:i',
            'capacity' => 'nullable|integer|min:0',
            'terms' => 'nullable|string|max:2000',
        ]);
    }

    /**
     * Guard: every product in an event menu must belong to the active business.
     */
    private function assertMenuProductsActive(array $menu): void
    {
        foreach ($menu as $item) {
            if (! empty($item['product_id'])) {
                $this->assertProductIdInActiveBusiness((int) $item['product_id']);
            }
        }
    }

    /**
     * Persist the product name alongside each menu line.
     *
     * The menu is stored as a JSON snapshot so the frontend can render dish
     * names in the view/edit/convert modals even after a product is renamed,
     * deactivated or soft-deleted. New lines are stamped with the live product
     * name; existing lines keep their stored name so an edit does not silently
     * overwrite a historical quote with a renamed dish.
     */
    private function snapshotMenuNames(array $menu): array
    {
        $ids = array_values(array_filter(array_map(fn ($i) => $i['product_id'] ?? null, $menu)));
        $names = \App\Models\Product::whereIn('id', $ids)->pluck('name', 'id');

        return array_map(function ($item) use ($names) {
            $id = $item['product_id'] ?? null;
            $item['name'] = $item['name'] ?? ($names[$id] ?? ("Product #{$id}"));

            return $item;
        }, $menu);
    }

    public function present(CateringEvent $e): array
    {
        return [
            'id' => $e->id,
            'title' => $e->title,
            'event_type' => $e->event_type,
            'client_name' => $e->client_name,
            'client_phone' => $e->client_phone,
            'event_date' => $e->event_date?->toDateString(),
            'event_time' => $e->event_time,
            'venue' => $e->venue,
            'guests' => $e->guests,
            'capacity' => $e->capacity,
            'menu' => $e->menu,
            'pricing_mode' => $e->pricing_mode,
            'per_head_rate' => $e->per_head_rate,
            'package_price' => $e->package_price,
            'discount' => $e->discount,
            'extra_items' => $e->extra_items,
            'terms' => $e->terms,
            'total' => $e->total,
            'advance_paid' => $e->advance_paid,
            'balance' => round(max(0, (float) $e->total - (float) $e->advance_paid), 2),
            'status' => $e->status,
            'customer_id' => $e->customer_id,
            'venue_id' => $e->venue_id,
            'package_id' => $e->package_id,
            'converted_order_id' => $e->converted_order_id,
            'completed_at' => $e->completed_at?->toISOString(),
            'stock_deducted_at' => $e->stock_deducted_at?->toISOString(),
            'created_at' => $e->created_at,
            'updated_at' => $e->updated_at,
        ];
    }

    /**
     * An advance can never exceed the event total (matching the advance endpoint
     * cap), so a client cannot create/update an event with advance_paid > total.
     */
    private function clampAdvance(float $total, $advance): float
    {
        return round(min($total, max(0, (float) $advance)), 2);
    }

    /**
     * Human-readable, collision-resistant receipt number for a payment ledger row.
     */
    private function receiptNo(): string
    {
        return 'CP-'.now()->format('ymdHis').'-'.strtoupper(substr(md5(uniqid('', true)), 0, 6));
    }

    /**
     * Conflict/warning metadata for a persisted event (used to decorate the
     * store/update response so the UI can surface an overlap immediately).
     */
    private function conflictMeta(CateringEvent $event): array
    {
        return $this->conflictMetaFrom(
            $event->event_date,
            $event->venue,
            (int) $event->guests,
            (int) $event->capacity,
            (int) $event->id,
        );
    }

    /**
     * Shared conflict detection for a proposed event slot.
     *
     * @return array{conflicts: array, warnings: array}
     */
    private function conflictMetaFrom($date, $venue, int $guests, int $capacity, ?int $excludeId): array
    {
        $warnings = [];
        $conflicts = [];

        if ($guests > 0 && $capacity > 0 && $guests > $capacity) {
            $warnings[] = "Guests ({$guests}) exceed the stated capacity ({$capacity}).";
        }

        $venue = trim((string) $venue);
        if ($venue === '') {
            return ['conflicts' => $conflicts, 'warnings' => $warnings];
        }

        $base = CateringEvent::query()
            ->whereDate('event_date', $date)
            ->where('venue', $venue)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId));

        $overlaps = (clone $base)->get();
        $venueCapacity = (int) (clone $base)->max('capacity');

        foreach ($overlaps as $other) {
            $conflicts[] = [
                'id' => $other->id,
                'title' => $other->title,
                'client_name' => $other->client_name,
                'event_date' => $other->event_date?->toDateString(),
                'event_time' => $other->event_time,
                'guests' => $other->guests,
                'capacity' => $other->capacity,
                'status' => $other->status,
            ];
        }

        if ($overlaps->isNotEmpty() && $venueCapacity > 0) {
            $sum = $guests + (int) $overlaps->sum('guests');
            if ($sum > $venueCapacity) {
                $warnings[] = "Combined guests ({$sum}) exceed the venue's implied capacity ({$venueCapacity}) on "
                    .\Illuminate\Support\Carbon::parse($date)->toDateString()." at {$venue}.";
            }
        }

        return ['conflicts' => $conflicts, 'warnings' => $warnings];
    }
}
