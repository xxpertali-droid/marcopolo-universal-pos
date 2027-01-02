<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\GuardsBusinessType;
use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Models\Setting;
use App\Services\AuditService;
use App\Services\DeviceService;
use Illuminate\Http\Request;

/**
 * Universal Device Hub.
 *
 * Every hardware device (scanner, printer, payment terminal, cash drawer,
 * scale, display, shelf label, attendance reader, terminal) is registered
 * here. Cashiers read (to render device status / a printer selector); only
 * admins register/update/revoke. Device mutations are always business-type
 * scoped (a device is stamped with the active business type on create) and
 * branch scoped, and every mutation records a real DeviceActivityLog row.
 */
class DeviceController extends Controller
{
    use GuardsBusinessType;

    public function __construct(
        private readonly DeviceService $devices,
        private readonly AuditService $audit,
    ) {}

    /**
     * List devices. Supports ?branch_id, ?category, ?status, ?q.
     * Cashiers read this to show device status / pick a printer.
     */
    public function index(Request $request)
    {
        $query = Device::with(['branch:id,name', 'assignedUser:id,name'])
            ->where(Setting::activeBusinessScope())
            ->when($request->filled('branch_id'), fn ($q) => $q->where('branch_id', $request->integer('branch_id')))
            ->when($request->filled('category'), fn ($q) => $q->where('device_category', $request->string('category')))
            ->when($request->filled('status'), fn ($q) => $q->where('connection_status', $request->string('status')))
            ->when($request->filled('active'), fn ($q) => $q->where('is_active', $request->boolean('active')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = '%'.$request->string('q').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $term)
                    ->orWhere('identifier', 'like', $term)
                    ->orWhere('model', 'like', $term)
                    ->orWhere('serial_number', 'like', $term));
            })
            ->orderBy('name');

        return response()->json([
            'success' => true,
            'message' => 'Devices retrieved',
            'data' => $query->get()->map(fn (Device $d) => $this->present($d)),
        ]);
    }

    /**
     * A device's lifecycle history (activity log), admin only.
     */
    public function activity(Request $request, Device $device)
    {
        $this->assertInScope($device);

        $per = min(max((int) $request->input('per_page', 25), 1), 100);
        $logs = $device->activity()->with('user:id,name')
            ->latest('created_at')
            ->paginate($per);

        return response()->json([
            'success' => true,
            'message' => 'Device activity retrieved',
            'data' => $logs->items(),
            'meta' => [
                'current_page' => $logs->currentPage(),
                'last_page' => $logs->lastPage(),
                'per_page' => $logs->perPage(),
                'total' => $logs->total(),
            ],
        ]);
    }

    /**
     * Register a device. The business_type is forced from the active install;
     * the category is derived from the concrete type; a raw token is issued
     * once and returned so the integration can authenticate as the device.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:150',
            'device_type' => 'required|string|max:60',
            'identifier' => 'required|string|max:120|unique:devices,identifier',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'assigned_user_id' => 'nullable|integer|exists:users,id',
            'model' => 'nullable|string|max:150',
            'manufacturer' => 'nullable|string|max:150',
            'serial_number' => 'nullable|string|max:150',
            'firmware_version' => 'nullable|string|max:60',
            'permissions' => 'nullable|array',
            'config' => 'nullable|array',
        ]);

        $device = $this->devices->create($data, $request->user()?->id);

        $this->audit->log(
            'device.registered',
            $request->user()?->id,
            ['device_id' => $device->id, 'type' => $device->device_type, 'category' => $device->device_category],
            "Registered device {$device->name}",
            Device::class,
            $device->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Device registered',
            // The raw token is returned ONCE (it is not retrievable again).
            'data' => array_merge($this->present($device->load(['branch:id,name', 'assignedUser:id,name'])), [
                'token' => $device->getAttribute('raw_token'),
            ]),
        ], 201);
    }

    public function update(Request $request, Device $device)
    {
        $this->assertInScope($device);

        $data = $request->validate([
            'name' => 'sometimes|string|max:150',
            'identifier' => 'sometimes|string|max:120|unique:devices,identifier,'.$device->id,
            'branch_id' => 'sometimes|nullable|integer|exists:branches,id',
            'assigned_user_id' => 'sometimes|nullable|integer|exists:users,id',
            'model' => 'sometimes|nullable|string|max:150',
            'manufacturer' => 'sometimes|nullable|string|max:150',
            'serial_number' => 'sometimes|nullable|string|max:150',
            'firmware_version' => 'sometimes|nullable|string|max:60',
            'connection_status' => 'sometimes|in:online,offline,error',
            'permissions' => 'sometimes|nullable|array',
            'config' => 'sometimes|nullable|array',
            'is_active' => 'sometimes|boolean',
        ]);

        $device = $this->devices->update($device, $data, $request->user()?->id);

        $this->audit->log(
            'device.updated',
            $request->user()?->id,
            ['device_id' => $device->id],
            "Updated device {$device->name}",
            Device::class,
            $device->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Device updated',
            'data' => $this->present($device->fresh(['branch:id,name', 'assignedUser:id,name'])),
        ]);
    }

    /**
     * Revoke a device (keeps history). This is the hard kill-switch: the device
     * token is cleared so the integration can no longer authenticate.
     */
    public function revoke(Request $request, Device $device)
    {
        $this->assertInScope($device);
        $this->devices->revoke($device, $request->user()?->id);

        $this->audit->log(
            'device.revoked',
            $request->user()?->id,
            ['device_id' => $device->id],
            "Revoked device {$device->name}",
            Device::class,
            $device->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Device revoked',
            'data' => $this->present($device->fresh(['branch:id,name', 'assignedUser:id,name'])),
        ]);
    }

    /**
     * Re-activate a revoked/disabled device.
     */
    public function activate(Request $request, Device $device)
    {
        $this->assertInScope($device);
        $device->activate();
        $device->activity()->create(['user_id' => $request->user()?->id, 'event' => 'activated', 'description' => 'Device re-activated']);

        $this->audit->log(
            'device.activated',
            $request->user()?->id,
            ['device_id' => $device->id],
            "Activated device {$device->name}",
            Device::class,
            $device->id,
        );

        return response()->json([
            'success' => true,
            'message' => 'Device activated',
            'data' => $this->present($device->fresh(['branch:id,name', 'assignedUser:id,name'])),
        ]);
    }

    /**
     * Remote logout: clear the assigned user. The device itself stays registered.
     */
    public function logout(Request $request, Device $device)
    {
        $this->assertInScope($device);
        $device = $this->devices->logout($device, $request->user()?->id);

        return response()->json([
            'success' => true,
            'message' => 'Device logged out',
            'data' => $this->present($device->fresh(['branch:id,name', 'assignedUser:id,name'])),
        ]);
    }

    /**
     * Heartbeat endpoint — called BY the device, authenticated with its raw
     * token (not a user session). Updates connection status + last_active_at.
     */
    public function heartbeat(Request $request)
    {
        $request->validate([
            'token' => 'required|string',
            'status' => 'sometimes|in:online,offline,error',
        ]);

        $device = $this->devices->findByToken($request->string('token'));
        if (! $device) {
            return response()->json(['success' => false, 'message' => 'Invalid or revoked device token.'], 401);
        }

        $this->devices->heartbeat($device, $request->input('status', 'online'), $request->ip());

        return response()->json(['success' => true, 'message' => 'Heartbeat recorded']);
    }

    /**
     * Static metadata for the device form: categories, types per category,
     * and the fine-grained permissions the platform recognizes.
     */
    public function options()
    {
        return response()->json([
            'success' => true,
            'message' => 'Device options',
            'data' => [
                'categories' => Device::CATEGORIES,
                'types' => Device::types(),
                'permissions' => DeviceService::PERMISSIONS,
            ],
        ]);
    }

    /**
     * Present a device for JSON (never leaks the hashed token).
     */
    private function present(Device $d): array
    {
        return [
            'id' => $d->id,
            'name' => $d->name,
            'device_category' => $d->device_category,
            'category_label' => $d->category_label,
            'device_type' => $d->device_type,
            'identifier' => $d->identifier,
            'model' => $d->model,
            'manufacturer' => $d->manufacturer,
            'serial_number' => $d->serial_number,
            'firmware_version' => $d->firmware_version,
            'branch_id' => $d->branch_id,
            'branch' => $d->relationLoaded('branch') ? $d->branch?->name : null,
            'assigned_user_id' => $d->assigned_user_id,
            'assigned_user' => $d->relationLoaded('assignedUser') ? $d->assignedUser?->name : null,
            'connection_status' => $d->connection_status,
            'last_active_at' => $d->last_active_at,
            'permissions' => $d->permissions ?? [],
            'config' => $d->config ?? [],
            'is_active' => $d->is_active,
            'is_authorized' => $d->isAuthorized(),
            'revoked_at' => $d->revoked_at,
            'created_at' => $d->created_at,
        ];
    }

    /**
     * Enforce business-type + branch scope on a single record so a client
     * cannot read/mutate another vertical's or another branch's device by ID.
     */
    private function assertInScope(Device $device): void
    {
        $this->assertInActiveBusiness($device);
        $user = request()->user();
        if ($user && $user->branch_id && $device->branch_id && $device->branch_id !== $user->branch_id) {
            abort(403, 'This device belongs to another branch.');
        }
    }
}
