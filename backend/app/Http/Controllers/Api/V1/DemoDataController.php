<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditService;
use App\Services\DemoDataService;
use Database\Seeders\DemoDataSeeder;
use Illuminate\Http\Request;

class DemoDataController extends Controller
{
    /**
     * Seed the full Pakistani demo dataset (idempotent — safe to call twice).
     */
    public function seed()
    {
        app(DemoDataSeeder::class)->run();
        app(AuditService::class)->log('demo.seeded', auth()->id(), [], 'Demo data seeded');

        return response()->json([
            'success' => true,
            'message' => 'Demo data seeded successfully',
            'data' => ['seeded' => true],
        ]);
    }

    /**
     * Remove all demo records; genuine business data is never touched.
     */
    public function reset(DemoDataService $service)
    {
        $counts = $service->reset();
        app(AuditService::class)->log('demo.reset', auth()->id(), $counts, 'Demo data reset');

        return response()->json([
            'success' => true,
            'message' => 'Demo data removed',
            'data' => ['removed' => $counts],
        ]);
    }
}
