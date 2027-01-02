<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Services\AuditService;
use App\Services\BackupService;
use Illuminate\Http\Request;
use RuntimeException;

class BackupController extends Controller
{
    public function __construct(private readonly BackupService $service) {}

    /**
     * Backup history + settings + summary stats. Also the "error log": any
     * failed row is returned with its error message.
     */
    public function index()
    {
        $backups = Backup::with('creator:id,name')
            ->latest('created_at')
            ->limit(100)
            ->get();

        $latestSuccessful = Backup::where('status', 'completed')->latest('created_at')->first();
        $failed = Backup::where('status', 'failed')->count();

        return response()->json([
            'success' => true,
            'message' => 'Backups retrieved successfully',
            'data' => [
                'items' => $backups,
                'settings' => $this->service->settings(),
                'stats' => [
                    'count' => Backup::count(),
                    'completed' => Backup::where('status', 'completed')->count(),
                    'failed' => $failed,
                    'total_bytes' => (int) Backup::where('status', 'completed')->sum('size_bytes'),
                    'last_backup_at' => $latestSuccessful?->created_at?->toISOString(),
                    'last_backup_type' => $latestSuccessful?->type,
                ],
            ],
        ]);
    }

    /**
     * Create a manual backup. Accepts scope: full|database|files.
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'scope' => 'nullable|string|in:full,database,files',
        ]);

        $scope = $data['scope'] ?? 'full';

        // A full backup is a long synchronous job (zipping the database dump and
        // uploaded files). On a large install or a busy server it can exceed
        // PHP's default 30s max_execution_time and abort mid-way with a 500, so
        // lift the limit for this request only.
        @set_time_limit(0);

        try {
            $backup = $this->service->create('manual', $scope, $request->user()->id, 'Manual backup');
            app(AuditService::class)->log('backup.created', $request->user()->id, ['scope' => $scope, 'size' => $backup->size_bytes], 'Backup created', Backup::class, $backup->id);
            return response()->json([
                'success' => true,
                'message' => 'Backup created successfully',
                'data' => $backup,
            ], 201);
        } catch (RuntimeException $e) {
            // Record the failure so the error log stays accurate.
            $backup = Backup::create([
                'filename' => 'backup-failed-'.now()->format('Ymd_His').'-'.substr(md5($e->getMessage()), 0, 6).'.zip',
                'type' => 'manual',
                'scope' => $scope,
                'size_bytes' => 0,
                'status' => 'failed',
                'created_by' => $request->user()->id,
                'error' => $e->getMessage(),
            ]);

            app(AuditService::class)->log('backup.failed', $request->user()->id, ['scope' => $scope, 'error' => $e->getMessage()], 'Backup failed', Backup::class, $backup->id);

            return response()->json([
                'success' => false,
                'message' => 'Backup failed: '.$e->getMessage(),
                'data' => $backup,
            ], 500);
        }
    }

    /**
     * Download the backup archive.
     */
    public function download(Backup $backup)
    {
        if ($backup->status !== 'completed' || !is_file($backup->path)) {
            return response()->json([
                'success' => false,
                'message' => 'This backup is not available for download.',
            ], 404);
        }

        return response()->download($backup->path, $backup->filename);
    }

    /**
     * Validate a backup's integrity (manifest, checksums, safe entries, DB dump)
     * without writing anything. The result doubles as the compatibility check a
     * restore relies on.
     */
    public function verify(Backup $backup)
    {
        $result = $this->service->verify($backup);

        return response()->json([
            'success' => $result['verified'],
            'message' => $result['verified'] ? 'Backup integrity verified.' : 'Backup integrity check failed.',
            'data' => $result,
        ], $result['verified'] ? 200 : 422);
    }

    /**
     * Accept an uploaded backup archive, verify it and record it so the
     * standard restore flow (with its safety backup) can then be used.
     */
    public function upload(Request $request)
    {
        // Only a present upload is enforced here; the archive itself is
        // validated (extension, zip integrity, manifest + checksums) by the
        // service, since finfo MIME detection is unreliable on Windows/PHP.
        $request->validate([
            'backup' => 'required|file|max:524288',
        ]);

        try {
            $backup = $this->service->upload($request->file('backup'), $request->user()->id);
            app(AuditService::class)->log('backup.uploaded', $request->user()->id, ['scope' => $backup->scope, 'size' => $backup->size_bytes], 'Backup uploaded and verified', Backup::class, $backup->id);

            return response()->json([
                'success' => true,
                'message' => 'Backup uploaded and verified.',
                'data' => $backup,
            ], 201);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Upload failed: '.$e->getMessage(),
            ], 422);
        }
    }

    /**
     * Restore. Always validates integrity, then creates a safety backup first;
     * aborts if either fails.
     */
    public function restore(Request $request, Backup $backup)
    {
        try {
            $result = $this->service->restore($backup, $request->user()->id);
            app(AuditService::class)->log('backup.restored', $request->user()->id, $result, 'Restore from '.$backup->filename, Backup::class, $backup->id);
            return response()->json([
                'success' => true,
                'message' => 'Restore completed successfully',
                'data' => $result,
            ]);
        } catch (RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Restore failed: '.$e->getMessage(),
            ], 422);
        }
    }

    public function destroy(Request $request, Backup $backup)
    {
        $this->service->destroy($backup);
        app(AuditService::class)->log('backup.deleted', $request->user()->id, ['filename' => $backup->filename], 'Backup deleted', Backup::class, $backup->id);

        return response()->json([
            'success' => true,
            'message' => 'Backup deleted successfully',
        ]);
    }

    /**
     * Bulk-delete backups. Each record is deleted independently inside a
     * transaction; per-record failures are reported rather than aborting the
     * whole batch. Idempotent via a client `request_id`.
     */
    public function bulk(Request $request)
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:100',
            'ids.*' => 'required|integer',
            'action' => 'required|string|in:delete',
            'request_id' => 'nullable|string|max:64',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));

        if (! empty($data['request_id'])) {
            $prior = \Illuminate\Support\Facades\Cache::get('bulk.result.'.$data['request_id']);
            if ($prior !== null) {
                return response()->json(['success' => true, 'message' => 'Bulk action already applied (idempotent replay).', 'data' => $prior]);
            }
        }

        $rows = Backup::whereIn('id', $ids)->get();
        if ($rows->count() !== count($ids)) {
            $found = $rows->pluck('id')->all();
            $missing = array_values(array_diff($ids, $found));
            return response()->json([
                'success' => false,
                'message' => 'Some selected backups could not be found.',
                'data' => ['missing' => $missing],
            ], 404);
        }

        $processed = 0;
        $failed = 0;
        $errors = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($rows, $request, &$processed, &$failed, &$errors) {
            foreach ($rows as $row) {
                try {
                    $filename = $row->filename;
                    $this->service->destroy($row);
                    app(AuditService::class)->log('backup.deleted', $request->user()->id, ['filename' => $filename], 'Backup deleted (bulk)', Backup::class, $row->id);
                    $processed++;
                } catch (\Throwable $e) {
                    $failed++;
                    $errors[] = "Backup #{$row->id}: {$e->getMessage()}";
                }
            }
        });

        $result = ['processed' => $processed, 'failed' => $failed, 'skipped' => [], 'errors' => $errors];

        if (! empty($data['request_id'])) {
            \Illuminate\Support\Facades\Cache::put('bulk.result.'.$data['request_id'], $result, now()->addHours(1));
        }

        return response()->json([
            'success' => true,
            'message' => "Deleted {$processed} backup(s)." . ($failed ? " {$failed} failed." : ''),
            'data' => $result,
        ]);
    }

    /**
     * Per-kind automatic schedule settings (daily/weekly/monthly, each with its
     * own retention count) + the default scope. The legacy single-select
     * `schedule` key is still accepted and mapped for backward compatibility.
     */
    public function updateSettings(Request $request)
    {
        $data = $request->validate([
            'schedule' => 'nullable|string|in:none,daily,weekly,monthly',
            'daily_enabled' => 'nullable|boolean',
            'daily_retention' => 'nullable|integer|min:1|max:365',
            'weekly_enabled' => 'nullable|boolean',
            'weekly_retention' => 'nullable|integer|min:1|max:52',
            'monthly_enabled' => 'nullable|boolean',
            'monthly_retention' => 'nullable|integer|min:1|max:24',
            'scope' => 'nullable|string|in:full,database,files',
        ]);

        $settings = $this->service->updateSettings($data);

        return response()->json([
            'success' => true,
            'message' => 'Backup settings updated successfully',
            'data' => $settings,
        ]);
    }

    public function cleanup()
    {
        $deleted = $this->service->cleanup();

        return response()->json([
            'success' => true,
            'message' => "Retention cleanup removed {$deleted} expired backup(s)",
            'data' => ['deleted' => $deleted],
        ]);
    }
}
