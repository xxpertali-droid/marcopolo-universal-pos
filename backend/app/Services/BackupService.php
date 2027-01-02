<?php

namespace App\Services;

use App\Models\Backup;
use App\Models\Setting;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use ZipArchive;

/**
 * Self-contained Backup & Restore service.
 *
 * A backup is a single ZIP containing:
 *   - database.sql  (a full mysqldump, when scope is database|full)
 *   - files.zip     (the public storage disk — product images, when scope is files|full)
 *   - manifest.json (format + app/php version + per-entry sha256 checksums)
 *
 * Every backup row records type/scope/size/status so the history doubles as the
 * error log (a failed row carries its error message). Every completed backup is
 * self-verified (manifest + checksums + safe entries) before it is recorded, so
 * a "completed" row always points at a valid archive.
 *
 * Restore is always preceded by a fresh, VERIFIED "safety backup" of the
 * CURRENT state — if that safety backup cannot be created or does not verify,
 * the restore is aborted, so a restore can never destroy data without a
 * verified recovery copy.
 *
 * Security:
 *   - Archive entries are validated against path traversal (`..`, absolute
 *     paths, drive letters) before any extraction.
 *   - Backups live under storage/app/backups (not web-accessible) and are only
 *     served by an authenticated admin download route.
 *   - Only the public storage disk + a DB dump are archived. The .env file and
 *     app secrets are never included (the manifest asserts the entry set).
 *
 * Scheduling (Asia/Karachi, per the product spec):
 *   - Daily   at 02:00, retaining the 7 most recent successful daily backups.
 *   - Weekly  on Sunday 03:00, retaining the 4 most recent.
 *   - Monthly on the 1st at 04:00, retaining the 12 most recent.
 *   Manual backups are never pruned; the single most recent successful backup
 *   (of any kind) is never pruned.
 */
class BackupService
{
    public const SCHEDULE_KINDS = ['daily', 'weekly', 'monthly'];
    public const SCOPES = ['full', 'database', 'files'];
    public const TIMEZONE = 'Asia/Karachi';
    public const MANIFEST_FORMAT = 1;

    /** Successful backups retained per schedule kind (product spec). */
    public const RETENTION_DEFAULTS = ['daily' => 7, 'weekly' => 4, 'monthly' => 12];

    /** Fixed local times per schedule kind. */
    public const SCHEDULE_TIMES = ['daily' => '02:00', 'weekly' => '03:00', 'monthly' => '04:00'];

    /** Fixed weekdays (0=Sunday) / day-of-month per schedule kind. */
    public const SCHEDULE_DAYS = ['daily' => null, 'weekly' => [0], 'monthly' => [1]];

    /** Entries that may appear in a backup archive (scope-dependent subset). */
    public const ALLOWED_ENTRIES = ['database.sql', 'files.zip', 'manifest.json'];

    public function dir(): string
    {
        // `backup.dir` lets the test suite (and deployments) keep backups in
        // their own directory. BackupTest used to share storage/app/backups,
        // and its tearDown() deletes that directory — a second test process
        // running at the same time had its zip work directory wiped and failed
        // in ZipArchive::close().
        $configured = config('backup.dir');

        return is_string($configured) && $configured !== ''
            ? rtrim($configured, '/\\')
            : storage_path('app/backups');
    }

    /* ------------------------------ settings ------------------------------ */

    public function settings(): array
    {
        $schedules = [];
        foreach (self::SCHEDULE_KINDS as $kind) {
            $schedules[$kind] = [
                'enabled' => $this->scheduleEnabled($kind),
                'retention' => $this->retentionFor($kind),
                'time' => self::SCHEDULE_TIMES[$kind],
                'days' => self::SCHEDULE_DAYS[$kind],
            ];
        }

        return [
            'schedules' => $schedules,
            'scope' => Setting::value('backup_scope', 'full'),
            'timezone' => self::TIMEZONE,
        ];
    }

    /**
     * Persist schedule settings. Accepts the new per-kind keys
     * (daily_enabled/daily_retention, weekly_*, monthly_*, scope) and, for
     * backward compatibility, the legacy single-select `schedule` key (mapped
     * onto the matching kind's enabled flag).
     */
    public function updateSettings(array $data): array
    {
        // Legacy single-select mapping (old UI): enable exactly one kind.
        if (array_key_exists('schedule', $data)) {
            $legacy = (string) $data['schedule'];
            foreach (self::SCHEDULE_KINDS as $kind) {
                Setting::set('backup_'.$kind.'_enabled', $legacy === $kind ? '1' : '0');
            }
        }

        foreach (self::SCHEDULE_KINDS as $kind) {
            if (array_key_exists($kind.'_enabled', $data)) {
                Setting::set('backup_'.$kind.'_enabled', $data[$kind.'_enabled'] ? '1' : '0');
            } elseif (array_key_exists('backup_'.$kind.'_enabled', $data)) {
                Setting::set('backup_'.$kind.'_enabled', $data['backup_'.$kind.'_enabled'] ? '1' : '0');
            }
            if (array_key_exists($kind.'_retention', $data)) {
                Setting::set('backup_'.$kind.'_retention', (string) max(1, (int) $data[$kind.'_retention']));
            } elseif (array_key_exists('backup_'.$kind.'_retention', $data)) {
                Setting::set('backup_'.$kind.'_retention', (string) max(1, (int) $data['backup_'.$kind.'_retention']));
            }
        }

        if (array_key_exists('scope', $data)) {
            Setting::set('backup_scope', $data['scope']);
        }

        return $this->settings();
    }

    /**
     * Whether an automatic schedule kind is enabled. A legacy
     * `backup_schedule` value matching this kind is treated as enabled so an
     * existing install keeps its schedule after the model change.
     */
    public function scheduleEnabled(string $kind): bool
    {
        if (!in_array($kind, self::SCHEDULE_KINDS, true)) {
            return false;
        }
        $legacy = Setting::value('backup_schedule', 'none');

        return Setting::value('backup_'.$kind.'_enabled', $legacy === $kind ? '1' : '0') === '1';
    }

    public function retentionFor(string $kind): int
    {
        $default = self::RETENTION_DEFAULTS[$kind] ?? 7;

        return max(1, (int) Setting::value('backup_'.$kind.'_retention', $default));
    }

    /* ------------------------------- create ------------------------------- */

    /**
     * Create a backup. The archive is self-verified (manifest + checksums +
     * safe entries) before the row is recorded as completed; a failure throws
     * RuntimeException (the controller records a failed row).
     */
    public function create(string $type = 'manual', string $scope = 'full', ?int $userId = null, ?string $notes = null): Backup
    {
        if (!in_array($scope, self::SCOPES, true)) {
            $scope = 'full';
        }

        $this->ensureDir();
        $work = $this->dir().'/tmp-'.uniqid();
        if (!mkdir($work, 0775, true) && !is_dir($work)) {
            throw new RuntimeException('Could not create the backup working directory.');
        }

        try {
            $includesDatabase = in_array($scope, ['database', 'full'], true);
            $includesFiles = in_array($scope, ['files', 'full'], true);

            $entries = [];
            if ($includesDatabase) {
                $this->dumpDatabase($work.'/database.sql');
                $entries['database.sql'] = hash_file('sha256', $work.'/database.sql');
            }
            if ($includesFiles) {
                $this->zipPublicDisk($work.'/files.zip');
                $entries['files.zip'] = hash_file('sha256', $work.'/files.zip');
            }

            // A manifest records the checksums + version so integrity and
            // compatibility can be validated before a restore is allowed.
            file_put_contents($work.'/manifest.json', json_encode([
                'format' => self::MANIFEST_FORMAT,
                'created_at' => now()->toIso8601String(),
                'scope' => $scope,
                'app_version' => config('app.version', '1.0.0'),
                'php_version' => PHP_VERSION,
                'entries' => $entries,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $filename = sprintf('backup-%s-%s-%s.zip', $type, now()->format('Ymd_His'), substr(uniqid(), -4));
            $final = $this->dir().'/'.$filename;

            $zip = new ZipArchive();
            if ($zip->open($final, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the backup archive.');
            }
            foreach (glob($work.'/*') ?: [] as $entry) {
                if (is_file($entry)) {
                    $zip->addFile($entry, basename($entry));
                }
            }
            $zip->close();

            $backup = Backup::create([
                'filename' => $filename,
                'type' => $type,
                'scope' => $scope,
                'size_bytes' => filesize($final) ?: 0,
                'status' => 'completed',
                'created_by' => $userId,
                'notes' => $notes,
            ]);

            // A "completed" backup must point at a valid, verified archive.
            $check = $this->verify($backup);
            if (!$check['verified']) {
                $this->destroy($backup);
                throw new RuntimeException('Backup integrity check failed: '.implode('; ', $check['issues']));
            }

            return $backup;
        } finally {
            $this->rmrf($work);
        }
    }

    /* ------------------------------- verify ------------------------------- */

    /**
     * Validate an archive: safe entry names (no path traversal), manifest
     * presence/compatibility, per-entry sha256 checksums, and a non-empty DB
     * dump when the scope requires one. Returns a structured result whose
     * `verified` flag is false on any fatal issue (a restore must abort).
     */
    public function verify(Backup $backup): array
    {
        $result = [
            'verified' => false,
            'manifest_ok' => null,
            'checksum_ok' => null,
            'database_ok' => null,
            'files_ok' => null,
            'compatibility_ok' => null,
            'issues' => [],
            'warnings' => [],
            'detail' => [],
        ];

        if (!is_file($backup->path)) {
            $result['issues'][] = 'Backup file is missing on disk.';

            return $result;
        }

        $zip = new ZipArchive();
        if ($zip->open($backup->path) !== true) {
            $result['issues'][] = 'Backup archive is corrupt or unreadable.';

            return $result;
        }

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            $names[] = $name;
            if ($this->unsafeName($name)) {
                $result['issues'][] = 'Unsafe path in archive: '.$name;
            }
        }
        // The archive must contain only the expected manifest/scope entries.
        foreach ($names as $name) {
            if (!in_array($name, self::ALLOWED_ENTRIES, true)) {
                $result['issues'][] = 'Unexpected entry in archive: '.$name;
            }
        }

        // Manifest + checksums + compatibility.
        $manifestRaw = $zip->getFromName('manifest.json');
        if ($manifestRaw !== false) {
            $manifest = json_decode($manifestRaw, true);
            if (!is_array($manifest) || (int) ($manifest['format'] ?? 0) > self::MANIFEST_FORMAT) {
                $result['manifest_ok'] = false;
                $result['issues'][] = 'Manifest missing or uses an incompatible format.';
            } else {
                $result['manifest_ok'] = true;
                $checksumOk = true;
                foreach (($manifest['entries'] ?? []) as $name => $hash) {
                    $content = $zip->getFromName((string) $name);
                    if ($content === false || hash('sha256', $content) !== (string) $hash) {
                        $checksumOk = false;
                        $result['issues'][] = 'Checksum mismatch for '.$name.'.';
                    }
                }
                $result['checksum_ok'] = $checksumOk;
                $manifestScope = (string) ($manifest['scope'] ?? '');
                $result['compatibility_ok'] = in_array($manifestScope, self::SCOPES, true);
                if (!$result['compatibility_ok']) {
                    $result['issues'][] = 'Manifest scope is not a supported backup scope.';
                }
            }
        } else {
            // Legacy backup created before manifests existed: structural checks
            // still apply, but we can't confirm checksums.
            $result['manifest_ok'] = null;
            $result['warnings'][] = 'Legacy backup without a manifest; structural checks only.';
        }

        // Structural checks on the payload.
        $db = $zip->getFromName('database.sql');
        if ($db !== false) {
            $result['database_ok'] = strlen($db) > 0;
            if (!$result['database_ok']) {
                $result['issues'][] = 'Database dump is empty.';
            }
        } else {
            $result['database_ok'] = null; // files-only backup
        }
        $files = $zip->getFromName('files.zip');
        $result['files_ok'] = $files === false ? null : (strlen($files) > 0);

        $zip->close();

        // A database|full backup MUST carry a non-empty, valid dump.
        if (in_array($backup->scope, ['database', 'full'], true) && $result['database_ok'] !== true) {
            $result['issues'][] = 'Backup is scoped '.$backup->scope.' but has no valid database dump.';
        }

        $result['detail'] = [
            'scope' => $backup->scope,
            'entries' => $names,
            'manifest' => $manifest ?? null,
            'size_bytes' => filesize($backup->path) ?: 0,
        ];
        $result['verified'] = empty($result['issues']);

        return $result;
    }

    /* ------------------------------- restore ------------------------------ */

    /**
     * Restore a backup. Integrity + compatibility are validated FIRST, then a
     * fresh VERIFIED safety backup of the current state is created; if either
     * fails the restore aborts without touching any data.
     *
     * @return array{restored_database: bool, restored_files: bool, safety_backup_id: int, verified: bool}
     */
    public function restore(Backup $backup, ?int $userId = null): array
    {
        // 1. Validate the archive itself before touching anything.
        $check = $this->verify($backup);
        if (!$check['verified']) {
            throw new RuntimeException('Backup integrity check failed: '.implode('; ', $check['issues']));
        }

        // 2. Safety first: a fresh full backup of the CURRENT state. If it cannot
        // be created OR does not verify, we refuse to touch the data.
        $safety = $this->create('manual', 'full', $userId, 'Automatic safety backup before restore');
        $safetyCheck = $this->verify($safety);
        if (!$safetyCheck['verified']) {
            throw new RuntimeException('Could not create a valid safety backup; restore aborted.');
        }

        $work = $this->dir().'/tmp-'.uniqid();
        if (!mkdir($work, 0775, true) && !is_dir($work)) {
            throw new RuntimeException('Could not create the restore working directory.');
        }

        try {
            $zip = new ZipArchive();
            if ($zip->open($backup->path) !== true) {
                throw new RuntimeException('The backup archive is corrupt or unreadable.');
            }
            $this->safeExtract($zip, $work);
            $zip->close();

            $restoredDatabase = false;
            $restoredFiles = false;

            if (is_file($work.'/database.sql')) {
                $this->importDatabase($work.'/database.sql');
                $restoredDatabase = true;
                // The external `mysql` process dropped + recreated the database,
                // which invalidates this process's pooled connection. Reconnect
                // so the very next request hits the fresh schema.
                DB::purge();
                DB::reconnect();
            }
            if (is_file($work.'/files.zip')) {
                $this->extractFiles($work.'/files.zip');
                $restoredFiles = true;
            }

            return [
                'restored_database' => $restoredDatabase,
                'restored_files' => $restoredFiles,
                'safety_backup_id' => $safety->id,
                'verified' => true,
            ];
        } finally {
            $this->rmrf($work);
        }
    }

    /* ------------------------------- upload ------------------------------- */

    /**
     * Accept an uploaded backup archive, store it, verify it and return the
     * recorded row. A failed verification deletes the stored archive and row
     * and throws, so a corrupt upload is never accepted.
     */
    public function upload(UploadedFile $file, ?int $userId = null): Backup
    {
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?? '');
        if (!in_array($ext, ['zip'], true)) {
            throw new RuntimeException('Only ZIP backup archives can be uploaded.');
        }

        $this->ensureDir();
        $filename = 'backup-uploaded-'.now()->format('Ymd_His').'-'.substr(md5((string) microtime(true)), 0, 6).'.zip';
        $dest = $this->dir().'/'.$filename;

        if (!$file->move($this->dir(), $filename)) {
            throw new RuntimeException('Could not store the uploaded backup.');
        }

        // Determine the real scope from the payload so verify() (which enforces
        // "a database|full backup must carry a dump") uses the right expectation.
        $zip = new ZipArchive();
        if ($zip->open($dest) !== true) {
            @unlink($dest);
            throw new RuntimeException('Uploaded file is not a valid ZIP archive.');
        }
        $hasDb = $zip->locateName('database.sql') !== false;
        $hasFiles = $zip->locateName('files.zip') !== false;
        $zip->close();

        $scope = $hasDb && $hasFiles ? 'full' : ($hasDb ? 'database' : ($hasFiles ? 'files' : null));
        if ($scope === null) {
            @unlink($dest);
            throw new RuntimeException('Uploaded archive contains no backup payload.');
        }

        $backup = Backup::create([
            'filename' => $filename,
            'type' => 'manual',
            'scope' => $scope,
            'size_bytes' => filesize($dest) ?: 0,
            'status' => 'completed',
            'created_by' => $userId,
            'notes' => 'Uploaded backup',
        ]);

        $check = $this->verify($backup);
        if (!$check['verified']) {
            $this->destroy($backup);
            throw new RuntimeException('Uploaded archive failed integrity verification: '.implode('; ', $check['issues']));
        }

        return $backup;
    }

    /* ------------------------------- cleanup ------------------------------ */

    /**
     * Delete a backup (file + row). Never runs automatically on the latest
     * successful backup — that is guarded by cleanup().
     */
    public function destroy(Backup $backup): void
    {
        if (is_file($backup->path)) {
            @unlink($backup->path);
        }
        $backup->delete();
    }

    /**
     * Apply per-kind retention. Only ENABLED schedules are pruned, only their
     * own completed backups beyond the retention count are removed, and:
     *   - manual backups are never pruned;
     *   - the single most recent successful backup (of any kind) is never
     *     pruned — a replacement must already exist (it is newer) or be created
     *     before cleanup runs, so a restore point is never lost.
     */
    public function cleanup(): int
    {
        $count = 0;
        $latestSuccessful = Backup::where('status', 'completed')->latest('created_at')->value('id');

        foreach (self::SCHEDULE_KINDS as $kind) {
            if (!$this->scheduleEnabled($kind)) {
                continue;
            }
            $retention = $this->retentionFor($kind);
            // Completed backups of this kind, newest first. Everything beyond the
            // retention window is pruned — except the single latest successful
            // backup of any kind, which is never removed (a restore point is
            // never lost; a newer replacement already exists).
            $kindBackups = Backup::where('type', $kind)
                ->where('status', 'completed')
                ->orderByDesc('created_at')
                ->get();

            foreach ($kindBackups->skip($retention) as $backup) {
                if ((int) $backup->id === (int) $latestSuccessful) {
                    continue;
                }
                $this->destroy($backup);
                $count++;
            }
        }

        return $count;
    }

    /* ------------------------------ scheduling ---------------------------- */

    /**
     * Scheduler entry point — runs only when the given schedule kind is
     * enabled. A failure is recorded as a failed row so the history/error log
     * stays accurate; it never crashes the scheduler.
     */
    public function runScheduledIfDue(string $kind): ?Backup
    {
        if (!in_array($kind, self::SCHEDULE_KINDS, true) || !$this->scheduleEnabled($kind)) {
            return null;
        }

        $scope = Setting::value('backup_scope', 'full');

        try {
            return $this->create($kind, $scope, null, 'Scheduled '.$kind.' backup');
        } catch (RuntimeException $e) {
            Backup::create([
                'filename' => 'backup-'.$kind.'-failed-'.now()->format('Ymd_His').'-'.substr(uniqid(), -4).'.zip',
                'type' => $kind,
                'scope' => $scope,
                'size_bytes' => 0,
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /* ------------------------------ internals ----------------------------- */

    private function ensureDir(): void
    {
        if (!is_dir($this->dir())) {
            mkdir($this->dir(), 0775, true);
        }
    }

    /**
     * True for a zip entry name that could escape the extraction target
     * (absolute path, drive letter, or a `..` segment).
     */
    private function unsafeName(string $name): bool
    {
        if ($name === '' || str_starts_with($name, '/') || (bool) preg_match('/^[A-Za-z]:/', $name)) {
            return true;
        }
        foreach (explode('/', str_replace('\\', '/', $name)) as $part) {
            if ($part === '..') {
                return true;
            }
        }

        return false;
    }

    /**
     * Extract every entry only after validating its name, so a crafted archive
     * can never write outside the target directory.
     */
    private function safeExtract(ZipArchive $zip, string $target): void
    {
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = (string) $zip->getNameIndex($i);
            if ($this->unsafeName($name)) {
                throw new RuntimeException('Unsafe path in archive: '.$name);
            }
        }
        if (!$zip->extractTo($target)) {
            throw new RuntimeException('Could not extract the archive.');
        }
    }

    private function dumpDatabase(string $outPath): void
    {
        $cfg = config('database.connections.'.config('database.default'));
        $env = ['MYSQL_PWD' => (string) ($cfg['password'] ?? '')];

        $cmd = [
            $this->bin('mysqldump'),
            '--single-transaction',
            '--quick',
            '--routines',
            '--triggers',
            '--no-tablespaces', // the app's MySQL user lacks PROCESS privilege
            '--result-file='.$outPath,
            '--host='.($cfg['host'] ?? '127.0.0.1'),
            '--port='.(string) ($cfg['port'] ?? 3306),
            '--user='.($cfg['username'] ?? 'root'),
            $cfg['database'] ?? 'marcopolo_pos',
        ];

        $result = $this->runProcess($cmd, $env, null, 600);
        if ($result['exit'] !== 0 && !is_file($outPath)) {
            throw new RuntimeException('mysqldump failed: '.substr($result['error'] ?: $result['output'], 0, 500));
        }
        if (!is_file($outPath) || filesize($outPath) === 0) {
            throw new RuntimeException('mysqldump produced an empty database dump.');
        }
    }

    private function importDatabase(string $sqlPath): void
    {
        $cfg = config('database.connections.'.config('database.default'));
        $db = $cfg['database'] ?? 'marcopolo_pos';
        $env = ['MYSQL_PWD' => (string) ($cfg['password'] ?? '')];

        // Recreate the schema cleanly.
        $reset = $this->runProcess([
            $this->bin('mysql'),
            '--host='.($cfg['host'] ?? '127.0.0.1'),
            '--port='.(string) ($cfg['port'] ?? 3306),
            '--user='.($cfg['username'] ?? 'root'),
            '-e',
            'DROP DATABASE IF EXISTS `'.$db.'`; CREATE DATABASE `'.$db.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;',
        ], $env, null, 300);
        if ($reset['exit'] !== 0) {
            throw new RuntimeException('Could not recreate the database: '.substr($reset['error'] ?: $reset['output'], 0, 500));
        }

        // Import the dump into the fresh schema.
        $import = $this->runProcess([
            $this->bin('mysql'),
            '--host='.($cfg['host'] ?? '127.0.0.1'),
            '--port='.(string) ($cfg['port'] ?? 3306),
            '--user='.($cfg['username'] ?? 'root'),
            $db,
        ], $env, file_get_contents($sqlPath), 600);
        if ($import['exit'] !== 0) {
            throw new RuntimeException('Database import failed: '.substr($import['error'] ?: $import['output'], 0, 500));
        }
    }

    private function zipPublicDisk(string $outPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the files archive.');
        }
        $this->addDirToZip($zip, storage_path('app/public'), '');
        $zip->close();
    }

    private function addDirToZip(ZipArchive $zip, string $dir, string $prefix): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        foreach ($items ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.'/'.$item;
            $local = $prefix === '' ? $item : $prefix.'/'.$item;
            if (is_dir($path)) {
                $this->addDirToZip($zip, $path, $local);
            } elseif (is_file($path)) {
                $zip->addFile($path, $local);
            }
        }
    }

    private function extractFiles(string $zipPath): void
    {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('The files archive is corrupt.');
        }
        $target = storage_path('app/public');
        if (!is_dir($target)) {
            mkdir($target, 0775, true);
        }
        $this->safeExtract($zip, $target);
        $zip->close();
    }

    private function bin(string $name): string
    {
        // Optional deployment override (MYSQL_BIN_DIR) for hosts whose PHP PATH
        // does not contain mysqldump/mysql.
        $dir = config('backup.mysql_bin_dir');
        if (is_string($dir) && $dir !== '') {
            $exe = DIRECTORY_SEPARATOR === '\\' ? $name.'.exe' : $name;
            $candidate = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$exe;
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        $default = 'C:/Program Files/MySQL/MySQL Server 8.4/bin/'.$name.'.exe';
        if (is_file($default)) {
            return $default;
        }
        // Fall back to a PATH lookup.
        return $name;
    }

    /**
     * Run a process with proc_open (array command — no shell, no quoting issues)
     * and capture stdout/stderr into log files under our own writable dir. This
     * deliberately avoids Symfony's Process temp file, which can fail on Windows
     * when the system temp dir is not writable for the PHP user.
     *
     * @param  array<int, string>  $cmd
     * @param  array<string, string>  $env
     * @return array{exit: int, output: string, error: string}
     */
    private function runProcess(array $cmd, array $env, ?string $input = null, int $timeout = 600): array
    {
        $this->ensureDir();
        $outFile = $this->dir().'/proc-out-'.uniqid().'.log';
        $errFile = $this->dir().'/proc-err-'.uniqid().'.log';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $outFile, 'w'],
            2 => ['file', $errFile, 'w'],
        ];

        // Merge the process env with the parent's (so PATH and other vars carry
        // over), keeping only string values (proc_open rejects non-strings).
        $envFull = array_merge($_SERVER, $_ENV, $env);
        $envFull = array_filter($envFull, 'is_string');

        $proc = @proc_open($cmd, $descriptors, $pipes, null, $envFull);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not start process: '.implode(' ', $cmd));
        }

        if ($input !== null && isset($pipes[0])) {
            $written = 0;
            $len = strlen($input);
            while ($written < $len) {
                $n = fwrite($pipes[0], substr($input, $written));
                if ($n === false || $n === 0) {
                    break;
                }
                $written += $n;
            }
        }
        if (isset($pipes[0])) {
            fclose($pipes[0]);
        }

        $start = time();
        $status = proc_get_status($proc);
        while ($status['running']) {
            if (time() - $start > $timeout) {
                proc_terminate($proc);
                throw new RuntimeException('Process timed out after '.$timeout.'s.');
            }
            usleep(100000);
            $status = proc_get_status($proc);
        }

        $exit = proc_close($proc);
        $output = is_file($outFile) ? (string) file_get_contents($outFile) : '';
        $error = is_file($errFile) ? (string) file_get_contents($errFile) : '';
        @unlink($outFile);
        @unlink($errFile);

        return ['exit' => $exit === -1 ? (int) $status['exitcode'] : $exit, 'output' => $output, 'error' => $error];
    }

    /**
     * Recursively delete a directory, tolerating transient Windows file locks.
     *
     * On Windows a handle can outlive its logical close (antivirus scanning, OS
     * cache flushes, a just-closed ZipArchive), so unlink()/rmdir() may fail with
     * "Directory not empty" even though the operation succeeded. Laravel turns a
     * raw warning into an ErrorException, which would abort an otherwise
     * successful, verified backup. We therefore:
     *   - suppress the warning, so a transient lock never becomes fatal;
     *   - retry a few times, re-listing each pass so an entry that appears
     *     mid-removal (e.g. a scanner's temp file) is caught on the next pass;
     *   - never throw from cleanup — a leftover tmp-* folder is logged, and is
     *     far less harmful than aborting a completed backup/restore.
     */
    private function rmrf(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->removeTree($dir);
            if (!is_dir($dir)) {
                return; // fully removed
            }
            // Still there: an entry is locked or was (re)created. Wait briefly
            // for the handle to be released, then re-scan on the next pass.
            usleep(150_000);
        }

        if (is_dir($dir)) {
            Log::warning('Backup temp directory could not be fully removed', ['dir' => $dir]);
        }
    }

    /**
     * Best-effort deletion of $dir's contents (never touches anything outside
     * it). Warnings are suppressed and nothing is thrown; the caller retries.
     * Re-listing every call means entries that appear during removal are
     * candidates on the next pass.
     */
    private function removeTree(string $dir): void
    {
        try {
            $items = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($items as $item) {
                $path = $item->getPathname();
                if ($item->isDir()) {
                    @rmdir($path);
                } else {
                    @unlink($path);
                }
            }
        } catch (\Throwable $e) {
            // A directory vanishing mid-iteration (or a permissions hiccup) is a
            // cleanup-only problem; never escalate it into the caller.
            Log::warning('Backup temp directory removal pass aborted', [
                'dir' => $dir,
                'error' => $e->getMessage(),
            ]);
        }

        @rmdir($dir);
    }
}
