<?php

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Support\Facades\Request;

/**
 * Lightweight audit trail. Records who did what, when, and from where, for the
 * security-critical actions (auth, catalog mutations, financial events, backups,
 * demo data). Failures never break the primary action.
 */
class AuditService
{
    /**
     * @param  string  $action      e.g. product.created, auth.login, backup.restored
     * @param  int|null  $userId
     * @param  array  $metadata     arbitrary context (ids, names, counts…)
     * @param  string|null  $description
     * @param  class-string|null  $modelType
     * @param  int|null  $modelId
     */
    public function log(string $action, ?int $userId = null, array $metadata = [], ?string $description = null, ?string $modelType = null, ?int $modelId = null): void
    {
        try {
            AuditLog::create([
                'user_id' => $userId,
                'action' => $action,
                'description' => $description ?: $action,
                'model_type' => $modelType,
                'model_id' => $modelId,
                'ip' => Request::ip(),
                'user_agent' => substr((string) Request::userAgent(), 0, 512) ?: null,
                'metadata' => $metadata ?: null,
            ]);
        } catch (\Throwable $e) {
            // Audit logging must never break the request.
            report($e);
        }
    }

    /**
     * Convenience: log with the acting user resolved from a request.
     */
    public function forAction(\Illuminate\Http\Request $request, string $action, array $metadata = [], ?string $description = null, ?string $modelType = null, ?int $modelId = null): void
    {
        $this->log($action, $request->user()?->id, $metadata, $description, $modelType, $modelId);
    }
}
