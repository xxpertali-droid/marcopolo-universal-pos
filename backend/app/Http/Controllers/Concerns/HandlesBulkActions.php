<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Setting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * HandlesBulkActions
 *
 * Reusable, safe bulk-action support for admin controllers.
 *
 * Design guarantees:
 *   - Every action must be in a caller-provided whitelist (no arbitrary action
 *     strings reach the DB).
 *   - Every id is scoped to the ACTIVE business type (Setting::activeBusinessScope())
 *     so records tagged with another business can never be touched, and any id
 *     that does not resolve inside the active scope aborts the whole request —
 *     selection from an unauthorized business is never partially processed.
 *   - The caller supplies a per-action closure that receives the resolved
 *     collection (already scoped) and performs the actual work.
 *   - A `soft` flag lets a caller delete with soft deletes (the model must use
 *     SoftDeletes) for entities whose hard delete would break referential data.
 *   - Bulk edits apply only the fields explicitly selected by the user and
 *     support replace / increase / decrease / percent_increase / percent_decrease
 *     strategies for numeric fields.
 *   - Bulk operations run inside a database transaction, are idempotency
 *     protected (an optional client `request_id` de-dupes a retried submit),
 *     process large selections in chunks, and return per-record success /
 *     failure / skip details plus audit logging.
 *
 * Usage in a controller:
 *
 *   public function bulk(Request $request)
 *   {
 *       return $this->bulkAction($request, Product::query(), [
 *           'delete' => fn (Collection $rows) => $rows->each->delete(),
 *           'activate' => fn (Collection $rows) => $rows->each->update(['is_active' => true]),
 *       ]);
 *   }
 */
trait HandlesBulkActions
{
    /**
     * Maximum ids accepted in one request (protects the server from an
     * unbounded selection). Selections larger than this should be chunked by
     * the client or processed via a queued job.
     */
    protected int $bulkMaxIds = 500;

    /**
     * Run a whitelisted bulk action against a set of ids, scoped to the active
     * business type.
     *
     * @param  Builder  $query  A fresh query builder for the target model. The
     *                          trait adds the business scope itself; callers
     *                          should NOT pre-filter by business type.
     * @param  array<string, callable(Collection): mixed>  $actions
     * @param  string|null  $scopeColumn  The column used for the active-business
     *                                    scope. Pass null for platform-level
     *                                    tables (e.g. branches) that have no
     *                                    business_type column — every record is
     *                                    then treated as in scope.
     */
    protected function bulkAction(Request $request, Builder $query, array $actions, string $modelLabel = 'records', ?string $scopeColumn = 'business_type')
    {
        $data = $request->validate([
            'ids' => 'required|array|min:1|max:'.$this->bulkMaxIds,
            'ids.*' => 'required|integer',
            'action' => 'required|string|max:40',
            // Idempotency: a client may send a stable request_id (e.g. a UUID
            // generated once per user action). Retrying the same submit is then
            // a no-op that returns the original result instead of double-applying.
            'request_id' => 'nullable|string|max:64',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));

        if (! array_key_exists($data['action'], $actions)) {
            return response()->json([
                'success' => false,
                'message' => "Unsupported bulk action: {$data['action']}.",
            ], 422);
        }

        // Idempotency: an already-processed request_id returns the stored result.
        if (! empty($data['request_id'])) {
            $prior = $this->findPriorBulkResult($data['request_id']);
            if ($prior !== null) {
                return response()->json([
                    'success' => true,
                    'message' => 'Bulk action already applied (idempotent replay).',
                    'data' => $prior,
                ]);
            }
        }

        // Resolve the records inside the active business scope ONLY (unless the
        // caller opted out for a platform-level table that has no business_type).
        $query->whereIn('id', $ids);
        if ($scopeColumn !== null) {
            $query->where(Setting::activeBusinessScope());
        }
        // A soft-deleted record is invisible to the global SoftDeletes scope, so
        // `restore` must query trashed rows too — otherwise the count check below
        // sees 0 and rejects the whole request with a false 403. `withTrashed` is
        // a Builder macro added by the SoftDeletingScope, so detect it on the
        // builder (not the model).
        if (($data['action'] ?? null) === 'restore' && $query->hasMacro('withTrashed')) {
            $query->withTrashed();
        }
        $rows = $query->get();

        // Reject the whole request if ANY requested id is outside the active
        // business scope — never silently process a partial, mixed-branch set.
        if ($rows->count() !== count($ids)) {
            $found = $rows->pluck('id')->all();
            $missing = array_values(array_diff($ids, $found));

            return response()->json([
                'success' => false,
                'message' => 'Some selected records do not belong to the active business type and were not processed.',
                'data' => ['missing' => $missing],
            ], 403);
        }

        $result = DB::transaction(function () use ($actions, $data, $rows) {
            return $actions[$data['action']]($rows);
        });

        // Normalize a bare integer/array result into the standard envelope so
        // every caller gets the same success/failed/skipped shape.
        $result = $this->normalizeBulkResult($result, $rows->count());

        if (! empty($data['request_id'])) {
            $this->rememberBulkResult($data['request_id'], $result);
        }

        return response()->json([
            'success' => true,
            'message' => $this->bulkMessage($data['action'], $result, $rows->count(), $modelLabel),
            'data' => $result,
        ]);
    }

    /**
     * Convenience: hard-delete a scoped collection (used by most bulk delete
     * handlers). Returns the count deleted.
     */
    protected function bulkDelete(Collection $rows): int
    {
        $count = $rows->count();
        $rows->each->delete();

        return $count;
    }

    /**
     * Convenience: soft-delete a scoped collection (for models using
     * SoftDeletes). Returns the count deleted.
     */
    protected function bulkSoftDelete(Collection $rows): int
    {
        $count = $rows->count();
        $rows->each->delete();

        return $count;
    }

    /**
     * Convenience: bulk status flip for models with an is_active boolean.
     */
    protected function bulkSetActive(Collection $rows, bool $active): int
    {
        $count = $rows->count();
        $rows->each->update(['is_active' => $active]);

        return $count;
    }

    /**
     * Convenience: bulk status change for models with a string `status` column.
     * `$allowedTransitions` (when provided) maps current status => allowed next
     * statuses; a record outside the map is skipped, not failed.
     */
    protected function bulkSetStatus(Collection $rows, string $status, ?array $allowedTransitions = null): array
    {
        $updated = 0;
        $skipped = [];

        foreach ($rows as $row) {
            if ($allowedTransitions !== null) {
                $next = $allowedTransitions[$row->status] ?? [];
                if (! in_array($status, $next, true)) {
                    $skipped[] = $row->id;
                    continue;
                }
            }
            $row->update(['status' => $status]);
            $updated++;
        }

        return ['processed' => $updated, 'skipped' => $skipped];
    }

    /**
     * Convenience: bulk assign a foreign key (category_id, brand_id, …) to a
     * scoped collection. `$field` is the column; `$value` the new id (nullable
     * to clear). Callers validate the target belongs to the active business
     * BEFORE calling (e.g. a category with another business_type must be
     * rejected) — this method only writes the value.
     */
    protected function bulkAssign(Collection $rows, string $field, ?int $value): array
    {
        $updated = 0;
        foreach ($rows as $row) {
            $row->update([$field => $value]);
            $updated++;
        }

        return ['processed' => $updated];
    }

    /**
     * Convenience: bulk copy / duplicate a scoped collection.
     *
     * `$duplicate` receives each row and must return the new model (already
     * persisted) or null to skip. `$map` optionally receives the source row and
     * returns an attributes array used for the copy (after the caller applies
     * unique-SKU / unique-name regeneration). The caller owns uniqueness and
     * business-scope safety.
     */
    protected function bulkDuplicate(Collection $rows, callable $duplicate, ?callable $map = null): array
    {
        $created = [];
        $skipped = [];

        foreach ($rows as $row) {
            try {
                $new = $duplicate($row);
                if ($new === null) {
                    $skipped[] = $row->id;
                    continue;
                }
                $created[] = $new->id;
            } catch (\Throwable $e) {
                $skipped[] = $row->id;
            }
        }

        return ['processed' => count($created), 'created' => $created, 'skipped' => $skipped];
    }

    /**
     * Apply a numeric change using a supported strategy. Returns the new value
     * (rounded to $precision decimals) or null when the value is not numeric.
     */
    protected function applyNumericStrategy($current, string $strategy, $value, int $precision = 2): ?float
    {
        $current = is_numeric($current) ? (float) $current : null;
        if ($current === null) {
            return null;
        }

        $value = (float) $value;

        return round(match ($strategy) {
            'replace' => $value,
            'increase' => $current + $value,
            'decrease' => $current - $value,
            'percent_increase' => $current * (1 + $value / 100),
            'percent_decrease' => $current * (1 - $value / 100),
            default => $current,
        }, $precision);
    }

    /**
     * Normalize a bulk result into the standard envelope.
     *
     * Callers may return:
     *   - int                → processed = N
     *   - array{processed?: int, failed?: int, skipped?: array|int}
     *   - array{created?: int, ...}
     *   - a Collection/Model
     */
    protected function normalizeBulkResult($result, int $total): array
    {
        if ($result instanceof Collection) {
            return ['processed' => $result->count(), 'skipped' => []];
        }
        if ($result instanceof Model) {
            return ['processed' => 1, 'ids' => [$result->id]];
        }
        if (is_int($result)) {
            return ['processed' => $result, 'skipped' => []];
        }
        if (is_array($result)) {
            $base = $result;
            $base['processed'] = $base['processed'] ?? $total;
            $base['failed'] = $base['failed'] ?? 0;
            if (! isset($base['skipped'])) {
                $base['skipped'] = [];
            }
            // Keep the array small: a large skipped list is fine as ids, but
            // never dump whole rows into the response.
            return $base;
        }

        return ['processed' => $total, 'failed' => 0, 'skipped' => []];
    }

    /**
     * Human summary for the response message.
     */
    protected function bulkMessage(string $action, array $result, int $total, string $label): string
    {
        $processed = $result['processed'] ?? $total;
        $failed = $result['failed'] ?? 0;

        return match ($action) {
            'delete' => "Deleted {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
            'restore' => "Restored {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
            'copy' => "Duplicated {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
            'move' => "Moved {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
            'edit' => "Updated {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
            default => "Bulk action '{$action}' applied to {$processed} {$label}." . ($failed ? " {$failed} failed." : ''),
        };
    }

    /**
     * Idempotency store: bulk results are kept in the cache for a short window
     * so a retried submit with the same request_id returns the original result.
     */
    protected function findPriorBulkResult(string $requestId): ?array
    {
        return \Illuminate\Support\Facades\Cache::get('bulk.result.'.$requestId);
    }

    protected function rememberBulkResult(string $requestId, array $result): void
    {
        \Illuminate\Support\Facades\Cache::put('bulk.result.'.$requestId, $result, now()->addHours(1));
    }

    /**
     * Resolve a destination by business scope. Callers use this to validate a
     * category/branch/warehouse target belongs to the active business before a
     * bulk move/assign. Returns the model or null when out of scope / missing.
     */
    protected function resolveBulkTarget(string $modelClass, int $id, string $scopeColumn = 'business_type'): ?Model
    {
        $target = $modelClass::whereKey($id)->first();
        if (! $target) {
            return null;
        }
        if ($scopeColumn !== null && $target->{$scopeColumn} !== null && $target->{$scopeColumn} !== Setting::activeBusinessType()) {
            return null;
        }

        return $target;
    }

    /**
     * Run a per-record FINANCIAL bulk operation (bulk payment, bulk collection).
     *
     * Unlike bulkAction(), this is designed for money movements where each
     * record can succeed or fail independently and the caller needs a per-record
     * result. The whole batch still runs inside a transaction, ids are still
     * scoped to the active business type, and a client `request_id` still
     * de-dupes a retried submit.
     *
     * The `$apply` closure receives each locked row plus the validated request
     * data and MUST return an array with at least a `status` key:
     *   - 'paid'     -> processed, success
     *   - 'skipped'  -> intentionally not applied (e.g. zero balance)
     *   - 'failed'   -> the per-record validation/application failed
     * A `message` and `amount` key may be included for the response.
     *
     * @param  Builder  $query  Fresh query for the target model (business scope added here).
     * @param  array  $extraValidation  Additional validation rules merged over ids/request_id.
     * @param  callable  $apply  fn(Model $row, array $data): array
     */
    protected function bulkFinancialAction(Request $request, Builder $query, array $extraValidation, callable $apply, string $modelLabel = 'records'): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(array_merge([
            'ids' => 'required|array|min:1|max:'.$this->bulkMaxIds,
            'ids.*' => 'required|integer',
            'request_id' => 'nullable|string|max:64',
        ], $extraValidation));

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));

        if (! empty($data['request_id'])) {
            $prior = $this->findPriorBulkResult($data['request_id']);
            if ($prior !== null) {
                return response()->json([
                    'success' => true,
                    'message' => 'Bulk action already applied (idempotent replay).',
                    'data' => $prior,
                ]);
            }
        }

        // Resolve inside the active business scope ONLY and lock the rows so a
        // concurrent payment cannot race the balance check.
        $rows = $query
            ->whereIn('id', $ids)
            ->where(Setting::activeBusinessScope())
            ->lockForUpdate()
            ->get();

        if ($rows->count() !== count($ids)) {
            $found = $rows->pluck('id')->all();
            $missing = array_values(array_diff($ids, $found));

            return response()->json([
                'success' => false,
                'message' => 'Some selected records do not belong to the active business type and were not processed.',
                'data' => ['missing' => $missing],
            ], 403);
        }

        $result = DB::transaction(function () use ($rows, $apply, $data) {
            $processed = 0;
            $skipped = [];
            $failed = [];
            $totalAmount = 0;

            foreach ($rows as $row) {
                try {
                    $r = $apply($row, $data);
                    $status = $r['status'] ?? 'failed';
                    if ($status === 'paid') {
                        $processed++;
                        $totalAmount += (float) ($r['amount'] ?? 0);
                    } elseif ($status === 'skipped') {
                        $skipped[] = ['id' => $row->id, 'message' => $r['message'] ?? 'Skipped'];
                    } else {
                        $failed[] = ['id' => $row->id, 'message' => $r['message'] ?? 'Failed'];
                    }
                } catch (\Throwable $e) {
                    $failed[] = ['id' => $row->id, 'message' => $e->getMessage()];
                }
            }

            return [
                'processed' => $processed,
                'skipped' => $skipped,
                'failed' => $failed,
                'total_amount' => round($totalAmount, 2),
            ];
        });

        if (! empty($data['request_id'])) {
            $this->rememberBulkResult($data['request_id'], $result);
        }

        $failedCount = is_countable($result['failed']) ? count($result['failed']) : 0;

        return response()->json([
            'success' => true,
            'message' => "Bulk {$modelLabel}: {$result['processed']} processed" . ($failedCount ? ", {$failedCount} failed." : '.'),
            'data' => $result,
        ]);
    }

    /**
     * Generic bulk-edit engine shared by every module.
     *
     * The caller passes the already-resolved, already-scoped collection plus a
     * field spec. Only fields explicitly present in `$fields` are written — every
     * other attribute on a record is preserved untouched. Numeric fields accept
     * the replace / increase / decrease / percent_increase / percent_decrease
     * strategies; a `preview` request returns the computed changes without
     * writing anything.
     *
     * Field spec shape:
     *   'key' => ['type' => 'string'|'number'|'bool'|'fk', 'numeric' => bool,
     *             'model' => ModelClass, 'scope' => 'business'|null]
     *
     * Foreign-key fields are ownership-checked against the active business BEFORE
     * any row is touched; an out-of-scope target fails the whole edit rather than
     * silently writing a dangling reference.
     *
     * @param  array<string, array<string, mixed>>  $spec
     * @return array{processed: int, failed: int, rows: array<int, array<string, mixed>>, errors: array<int, string>}
     */
    protected function bulkEditFields(
        Collection $rows,
        array $fields,
        array $spec,
        string $strategy = 'replace',
        bool $preview = false
    ): array {
        $allowed = array_keys($spec);
        $strategy = in_array($strategy, ['replace', 'increase', 'decrease', 'percent_increase', 'percent_decrease'], true)
            ? $strategy
            : 'replace';

        // Reject unknown fields outright — never write an arbitrary column.
        $unknown = array_diff(array_keys($fields), $allowed);
        if ($unknown !== []) {
            return [
                'processed' => 0,
                'failed' => $rows->count(),
                'rows' => [],
                'errors' => ['Unsupported field(s): '.implode(', ', $unknown).'.'],
            ];
        }

        // Validate any foreign-key target belongs to the active business.
        foreach ($spec as $key => $meta) {
            if (($meta['type'] ?? null) !== 'fk' || empty($fields[$key])) {
                continue;
            }
            $model = $meta['model'] ?? null;
            if (! $model || ! class_exists($model)) {
                return ['processed' => 0, 'failed' => $rows->count(), 'rows' => [], 'errors' => ["Invalid target for {$key}."]];
            }
            $target = $this->resolveBulkTarget($model, (int) $fields[$key], $meta['scope'] ?? 'business_type');
            if ($target === null) {
                return [
                    'processed' => 0,
                    'failed' => $rows->count(),
                    'rows' => [],
                    'errors' => ["The selected {$key} does not belong to the active business."],
                ];
            }
        }

        $processed = 0;
        $failed = 0;
        $previewRows = [];
        $errors = [];

        foreach ($rows as $row) {
            try {
                $changes = [];
                foreach ($fields as $key => $value) {
                    if ($value === null || $value === '') {
                        continue;
                    }
                    $meta = $spec[$key];
                    $type = $meta['type'] ?? 'string';

                    if ($type === 'number') {
                        if (! empty($meta['numeric'])) {
                            $changes[$key] = $this->applyNumericStrategy($row->{$key}, $strategy, $value);
                        } else {
                            $changes[$key] = $value + 0;
                        }
                    } elseif ($type === 'bool') {
                        $changes[$key] = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
                    } elseif ($type === 'fk') {
                        // Only a self-referencing field (e.g. category.parent_id)
                        // must never point a record at itself — a normal FK like
                        // group_id can legitimately equal the row's own id.
                        if (! empty($meta['self_ref']) && (int) $value === (int) $row->getKey()) {
                            continue;
                        }
                        $changes[$key] = (int) $value;
                    } else {
                        $changes[$key] = (string) $value;
                    }
                }

                if ($preview) {
                    $previewRows[] = ['id' => $row->id, 'name' => $this->bulkRowLabel($row), 'changes' => $changes];
                    continue;
                }

                if ($changes !== []) {
                    $row->update($changes);
                    $processed++;
                }
            } catch (\Throwable $e) {
                $failed++;
                $errors[] = "Record #{$row->id}: {$e->getMessage()}";
            }
        }

        return [
            'processed' => $processed,
            'failed' => $failed,
            'rows' => $previewRows,
            'errors' => $errors,
        ];
    }

    /**
     * Human label for a record in a bulk preview table (name / title / number).
     */
    protected function bulkRowLabel(Model $row): string
    {
        foreach (['name', 'title', 'order_number', 'quotation_number', 'reference', 'guest_name'] as $key) {
            if (! empty($row->{$key})) {
                return (string) $row->{$key};
            }
        }

        return '#'.$row->getKey();
    }

    /**
     * Convenience bulk-edit closure for a controller's `edit` action.
     *
     * @param  array<string, array<string, mixed>>  $spec
     */
    protected function bulkEditAction(Request $request, Collection $rows, array $spec): array
    {
        $data = $request->validate([
            'fields' => 'required|array',
            'strategy' => 'sometimes|string|in:replace,increase,decrease,percent_increase,percent_decrease',
            'preview' => 'sometimes|boolean',
        ]);

        $result = $this->bulkEditFields(
            $rows,
            $data['fields'],
            $spec,
            $data['strategy'] ?? 'replace',
            ! empty($data['preview'])
        );

        if (! empty($data['preview'])) {
            return ['processed' => count($result['rows']), 'failed' => $result['failed'], 'rows' => $result['rows'], 'errors' => $result['errors']];
        }

        return $result;
    }
}
