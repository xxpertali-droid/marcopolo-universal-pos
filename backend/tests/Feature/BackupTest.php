<?php

namespace Tests\Feature;

use App\Models\Backup;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

class BackupTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::create([
            'name' => 'Admin',
            'email' => 'admin-bk@example.com',
            'phone' => '+10000000101',
            'password' => 'password',
            'role' => 'admin',
            'status' => 'active',
        ]);
    }

    private function superOwner(): User
    {
        return User::create([
            'name' => 'Super Owner',
            'email' => 'owner-bk@example.com',
            'phone' => '+10000000103',
            'password' => 'password',
            'role' => 'super_owner',
            'status' => 'active',
        ]);
    }

    private function cashier(): User
    {
        return User::create([
            'name' => 'Cashier',
            'email' => 'cashier-bk@example.com',
            'phone' => '+10000000102',
            'password' => 'password',
            'role' => 'cashier',
            'status' => 'active',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Isolate the backup directory per test process. tearDown() deletes the
        // directory, so a shared one makes concurrent suite runs wipe each
        // other's zip work directory (the "BackupTest fails only in the full
        // suite" failures at ZipArchive::close()).
        config(['backup.dir' => storage_path('app/backups-test-'.getmypid())]);
    }

    protected function tearDown(): void
    {
        $dir = (new BackupService())->dir();
        if (is_dir($dir)) {
            File::deleteDirectory($dir);
        }
        parent::tearDown();
    }

    private function seedCompletedBackup(string $scope = 'full'): Backup
    {
        $service = app(BackupService::class);
        $backup = $service->create('manual', $scope, null, 'Test backup');
        // Force a real file so download/restore paths are exercised even for an
        // empty-public-disk environment.
        if (!is_file($backup->path)) {
            file_put_contents($backup->path, 'test');
        }
        return $backup;
    }

    /** Ensure the backup directory exists before writing a raw fixture file. */
    private function ensureDir(): void
    {
        $dir = (new BackupService())->dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
    }

    public function test_index_returns_history_settings_and_stats(): void
    {
        Backup::create([
            'filename' => 'backup-manual-20261201_010000.zip',
            'type' => 'manual',
            'scope' => 'full',
            'size_bytes' => 12345,
            'status' => 'completed',
        ]);

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/backups')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.items.0.filename', 'backup-manual-20261201_010000.zip')
            ->assertJsonStructure([
                'data' => [
                    'settings' => ['schedules' => ['daily', 'weekly', 'monthly'], 'scope', 'timezone'],
                    'stats' => ['count', 'completed', 'failed', 'total_bytes'],
                ],
            ]);
    }

    public function test_settings_expose_default_retention_and_times(): void
    {
        $this->actingAs($this->admin(), 'sanctum')
            ->getJson('/api/v1/backups')
            ->assertOk()
            ->assertJsonPath('data.settings.timezone', 'Asia/Karachi')
            ->assertJsonPath('data.settings.schedules.daily.retention', 7)
            ->assertJsonPath('data.settings.schedules.weekly.retention', 4)
            ->assertJsonPath('data.settings.schedules.monthly.retention', 12)
            ->assertJsonPath('data.settings.schedules.daily.time', '02:00')
            ->assertJsonPath('data.settings.schedules.weekly.time', '03:00')
            ->assertJsonPath('data.settings.schedules.monthly.time', '04:00');
    }

    public function test_admin_can_create_a_files_backup(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups', ['scope' => 'files'])
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $backup = Backup::latest('id')->first();
        $this->assertNotNull($backup);
        $this->assertSame('completed', $backup->status);
        $this->assertSame('files', $backup->scope);
        $this->assertTrue(is_file($backup->path), 'Backup file should exist on disk');
        $this->assertGreaterThan(0, (int) $backup->size_bytes);
    }

    public function test_admin_can_create_a_database_backup_containing_a_dump(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups', ['scope' => 'database'])
            ->assertStatus(201);

        $backup = Backup::latest('id')->first();
        $this->assertTrue(is_file($backup->path));

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($backup->path) === true);
        $this->assertNotFalse($zip->locateName('database.sql'), 'A database backup must contain database.sql');
        $this->assertNotFalse($zip->locateName('manifest.json'), 'A backup must contain a manifest');
        $zip->close();
    }

    public function test_admin_can_download_a_backup(): void
    {
        $admin = $this->admin();
        $backup = $this->seedCompletedBackup();

        $this->actingAs($admin, 'sanctum')
            ->getJson("/api/v1/backups/{$backup->id}/download")
            ->assertOk();
    }

    public function test_admin_can_delete_a_backup(): void
    {
        $admin = $this->admin();
        $backup = $this->seedCompletedBackup();
        $this->assertTrue(is_file($backup->path));

        $this->actingAs($admin, 'sanctum')
            ->deleteJson("/api/v1/backups/{$backup->id}")
            ->assertOk();

        $this->assertDatabaseMissing('backups', ['id' => $backup->id]);
        $this->assertFalse(is_file($backup->path));
    }

    public function test_admin_can_bulk_delete_backups(): void
    {
        $admin = $this->admin();
        $a = $this->seedCompletedBackup();
        $b = $this->seedCompletedBackup();
        $keep = $this->seedCompletedBackup();

        $res = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups/bulk', [
                'ids' => [$a->id, $b->id],
                'action' => 'delete',
            ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.processed', 2)
            ->assertJsonPath('data.failed', 0);

        $this->assertDatabaseMissing('backups', ['id' => $a->id]);
        $this->assertDatabaseMissing('backups', ['id' => $b->id]);
        $this->assertDatabaseHas('backups', ['id' => $keep->id]);
        $this->assertFalse(is_file($a->path));
        $this->assertFalse(is_file($b->path));
        $this->assertTrue(is_file($keep->path));
    }

    public function test_bulk_delete_rejects_unknown_backup_ids(): void
    {
        $admin = $this->admin();
        $a = $this->seedCompletedBackup();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups/bulk', [
                'ids' => [$a->id, 999999],
                'action' => 'delete',
            ])
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        // Nothing deleted on a partial miss.
        $this->assertDatabaseHas('backups', ['id' => $a->id]);
    }

    public function test_bulk_delete_is_idempotent_on_replay(): void
    {
        $admin = $this->admin();
        $a = $this->seedCompletedBackup();
        $requestId = 'bulk-test-'.uniqid();

        $first = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups/bulk', [
                'ids' => [$a->id],
                'action' => 'delete',
                'request_id' => $requestId,
            ])
            ->assertOk()
            ->assertJsonPath('data.processed', 1);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups/bulk', [
                'ids' => [$a->id],
                'action' => 'delete',
                'request_id' => $requestId,
            ])
            ->assertOk()
            ->assertJsonPath('data.processed', 1);

        $this->assertDatabaseMissing('backups', ['id' => $a->id]);
    }

    public function test_restoring_a_files_backup_creates_a_safety_backup(): void
    {
        $admin = $this->admin();
        $backup = $this->seedCompletedBackup('files');

        $response = $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/backups/{$backup->id}/restore")
            ->assertOk()
            ->assertJsonPath('success', true);

        // The restore must have created a fresh, verified safety backup.
        $safety = Backup::latest('id')->first();
        $this->assertNotSame($backup->id, $safety->id);
        $this->assertSame('completed', $safety->status);
        $this->assertTrue(is_file($safety->path));
        $this->assertTrue($response->json('data.restored_files'));
        $this->assertTrue($response->json('data.verified'));
        $this->assertArrayHasKey('safety_backup_id', $response->json('data'));
    }

    public function test_restore_missing_file_returns_error(): void
    {
        $admin = $this->admin();
        $backup = Backup::create([
            'filename' => 'missing-backup.zip',
            'type' => 'manual',
            'scope' => 'full',
            'size_bytes' => 0,
            'status' => 'completed',
        ]);

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/backups/{$backup->id}/restore")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_restore_aborts_on_invalid_backup(): void
    {
        $admin = $this->admin();
        $this->ensureDir();
        // A row pointing at a file that is NOT a valid zip archive.
        $backup = Backup::create([
            'filename' => 'not-a-zip.zip',
            'type' => 'manual',
            'scope' => 'full',
            'size_bytes' => 5,
            'status' => 'completed',
        ]);
        file_put_contents($backup->path, 'hello');

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/v1/backups/{$backup->id}/restore")
            ->assertStatus(422)
            ->assertJsonPath('success', false);
    }

    public function test_settings_can_be_updated_and_are_validated(): void
    {
        // Backup configuration is a super-owner-only operation (server-side).
        $super = $this->superOwner();

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/backups/settings', [
                'daily_enabled' => true,
                'daily_retention' => 10,
                'weekly_enabled' => false,
                'monthly_retention' => 12,
                'scope' => 'full',
            ])
            ->assertOk()
            ->assertJsonPath('data.schedules.daily.enabled', true)
            ->assertJsonPath('data.schedules.daily.retention', 10)
            ->assertJsonPath('data.schedules.weekly.enabled', false)
            ->assertJsonPath('data.schedules.monthly.retention', 12);

        $this->assertDatabaseHas('settings', ['key' => 'backup_daily_enabled', 'value' => '1']);
        $this->assertDatabaseHas('settings', ['key' => 'backup_daily_retention', 'value' => '10']);

        // Legacy single-select still works (mapped onto the matching kind).
        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/backups/settings', ['schedule' => 'weekly'])
            ->assertOk()
            ->assertJsonPath('data.schedules.weekly.enabled', true)
            ->assertJsonPath('data.schedules.daily.enabled', false);

        $this->actingAs($super, 'sanctum')
            ->putJson('/api/v1/backups/settings', ['daily_retention' => 0])
            ->assertStatus(422);
    }

    public function test_cleanup_prunes_per_kind_and_keeps_manual_and_latest(): void
    {
        $admin = $this->admin();
        $service = app(BackupService::class);
        $service->updateSettings(['daily_enabled' => true, 'daily_retention' => 2]);

        // 3 completed daily backups (newest = d3). created_at is set AFTER
        // creation (it is not mass-assignable), so ordering is deterministic.
        foreach (['d1', 'd2', 'd3'] as $i => $name) {
            $b = Backup::create([
                'filename' => $name.'.zip', 'type' => 'daily', 'scope' => 'full',
                'size_bytes' => 10, 'status' => 'completed',
            ]);
            $b->created_at = now()->subDays(3 - $i);
            $b->save();
        }
        // A manual backup — must never be pruned.
        $manual = Backup::create([
            'filename' => 'manual.zip', 'type' => 'manual', 'scope' => 'full',
            'size_bytes' => 10, 'status' => 'completed',
        ]);
        $manual->created_at = now()->subDays(30);
        $manual->save();

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/v1/backups/cleanup')
            ->assertOk();

        // 3 daily with retention 2 → 1 pruned (the oldest), manual kept.
        $this->assertDatabaseMissing('backups', ['filename' => 'd1.zip']);
        $this->assertDatabaseHas('backups', ['filename' => 'd2.zip']);
        $this->assertDatabaseHas('backups', ['filename' => 'd3.zip']);
        $this->assertDatabaseHas('backups', ['id' => $manual->id]);
    }

    public function test_cleanup_never_prunes_the_latest_successful_backup(): void
    {
        $service = app(BackupService::class);
        $service->updateSettings(['monthly_enabled' => true, 'monthly_retention' => 1]);

        // Two completed monthly backups; retention 1. The NEWEST must survive
        // even though it is beyond the kind's window (it is the latest overall).
        $old = Backup::create([
            'filename' => 'm1.zip', 'type' => 'monthly', 'scope' => 'full',
            'size_bytes' => 10, 'status' => 'completed',
        ]);
        $old->created_at = now()->subMonths(2);
        $old->save();
        $newest = Backup::create([
            'filename' => 'm2.zip', 'type' => 'monthly', 'scope' => 'full',
            'size_bytes' => 10, 'status' => 'completed',
        ]);
        $newest->created_at = now()->subMonth();
        $newest->save();

        $service->cleanup();

        $this->assertDatabaseMissing('backups', ['id' => $old->id]);
        $this->assertDatabaseHas('backups', ['id' => $newest->id]);
    }

    /**
     * Regression: on Windows an open file handle blocks deletion, so the final
     * rmdir() of a tmp-* work directory used to fail with "Directory not empty"
     * and, once Laravel turned the warning into an ErrorException, aborted an
     * otherwise successful backup (e.g. the safety backup before a business-type
     * switch). Cleanup must tolerate a transient lock and never throw.
     */
    public function test_rmrf_tolerates_a_locked_file_and_never_throws(): void
    {
        $service = app(BackupService::class);
        $this->ensureDir();

        $tmp = $service->dir().'/tmp-'.uniqid();
        mkdir($tmp, 0775, true);
        $locked = $tmp.'/locked.bin';
        file_put_contents($locked, 'x');

        // Hold an open handle to the file. On Windows this prevents deletion of
        // the file, which is what left the directory non-empty for the final
        // rmdir() in the buggy implementation.
        $handle = fopen($locked, 'rb');

        $rmrf = new \ReflectionMethod($service, 'rmrf');
        $rmrf->setAccessible(true);

        try {
            // Must NOT throw even though the file is locked.
            $rmrf->invoke($service, $tmp);
        } finally {
            fclose($handle);
        }

        // Once the lock is released, the same retry+re-scan path reaps the dir
        // it previously had to leave behind — no leftover temp state.
        $rmrf->invoke($service, $tmp);
        $this->assertDirectoryDoesNotExist($tmp);

        // Leftover temp state must never block a real backup.
        $backup = $service->create('manual', 'files', null, 'Test backup');
        $this->assertSame('completed', $backup->status);
    }

    public function test_verify_returns_manifest_and_checksum_status(): void
    {
        $backup = $this->seedCompletedBackup('files');

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/v1/backups/{$backup->id}/verify")
            ->assertOk()
            ->assertJsonPath('data.verified', true)
            ->assertJsonPath('data.manifest_ok', true)
            ->assertJsonPath('data.compatibility_ok', true)
            ->assertJsonPath('data.files_ok', true);
    }

    public function test_verify_rejects_a_corrupt_archive(): void
    {
        $this->ensureDir();
        $backup = Backup::create([
            'filename' => 'corrupt.zip', 'type' => 'manual', 'scope' => 'full',
            'size_bytes' => 4, 'status' => 'completed',
        ]);
        file_put_contents($backup->path, 'junk');

        $this->actingAs($this->admin(), 'sanctum')
            ->getJson("/api/v1/backups/{$backup->id}/verify")
            ->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.verified', false);
    }

    public function test_verify_rejects_path_traversal_entries(): void
    {
        $this->ensureDir();
        $path = (new BackupService())->dir().'/evil.zip';
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('../escape.txt', 'pwned');
        $zip->addFromString('manifest.json', json_encode(['format' => 1, 'scope' => 'files', 'entries' => []]));
        $zip->close();

        $backup = Backup::create([
            'filename' => 'evil.zip', 'type' => 'manual', 'scope' => 'files',
            'size_bytes' => filesize($path), 'status' => 'completed',
        ]);

        $result = app(BackupService::class)->verify($backup);
        $this->assertFalse($result['verified']);
        $this->assertNotEmpty(array_filter($result['issues'], fn ($i) => str_contains($i, 'Unsafe path')));

        // A restore must refuse it too.
        $this->actingAs($this->admin(), 'sanctum')
            ->postJson("/api/v1/backups/{$backup->id}/restore")
            ->assertStatus(422);
    }

    public function test_backup_archive_never_contains_env_or_secrets(): void
    {
        $backup = $this->seedCompletedBackup('full');

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($backup->path) === true);
        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();

        $this->assertNotContains('.env', $names);
        $this->assertNotContains('config', $names);
        foreach ($names as $name) {
            $this->assertFalse(str_contains($name, '.env'), 'No secret env file may be archived: '.$name);
        }
        $this->assertContains('manifest.json', $names);
    }

    public function test_upload_validates_and_records_a_backup(): void
    {
        $admin = $this->admin();
        // Build a valid zip with manifest + checksums via the service, then
        // upload it as a fresh file.
        $seed = $this->seedCompletedBackup('files');
        $file = new UploadedFile($seed->path, 'uploaded.zip', 'application/zip', null, true);

        $response = $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/backups/upload', ['backup' => $file])
            ->assertStatus(201)
            ->assertJsonPath('success', true);

        $uploaded = Backup::find($response->json('data.id'));
        $this->assertNotNull($uploaded);
        $this->assertTrue(is_file($uploaded->path));
        $this->assertSame('completed', $uploaded->status);
    }

    public function test_upload_rejects_a_corrupt_file(): void
    {
        $admin = $this->admin();
        $tmp = tempnam(sys_get_temp_dir(), 'bkp').'.zip';
        file_put_contents($tmp, 'not a zip');
        $file = new UploadedFile($tmp, 'bad.zip', 'application/zip', null, true);

        $this->actingAs($admin, 'sanctum')
            ->post('/api/v1/backups/upload', ['backup' => $file])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        @unlink($tmp);
    }

    public function test_rbac_cashier_forbidden_and_guest_unauthenticated(): void
    {
        $backup = $this->seedCompletedBackup();

        // Guests first — actingAs would otherwise persist for the rest of the test.
        $this->postJson('/api/v1/backups', ['scope' => 'files'])
            ->assertStatus(401);

        $this->getJson("/api/v1/backups/{$backup->id}/download")
            ->assertStatus(401);

        $this->actingAs($this->cashier(), 'sanctum')
            ->getJson('/api/v1/backups')
            ->assertStatus(403);
    }

    public function test_scheduled_backup_only_runs_when_due(): void
    {
        $service = app(BackupService::class);
        $service->updateSettings(['schedule' => 'weekly', 'scope' => 'files']);

        // Not due for 'daily'.
        $this->assertNull($service->runScheduledIfDue('daily'));
        // Due for 'weekly' → creates a real, verified backup.
        $backup = $service->runScheduledIfDue('weekly');
        $this->assertNotNull($backup);
        $this->assertSame('weekly', $backup->type);
        $this->assertSame('completed', $backup->status);
        $this->assertTrue(is_file($backup->path));

        // 'none' never runs.
        $service->updateSettings(['schedule' => 'none']);
        $this->assertNull($service->runScheduledIfDue('monthly'));
    }
}
