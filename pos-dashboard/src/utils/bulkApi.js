// bulkApi
//
// Helper for calling the shared bulk-action endpoints. Every bulk route
// follows the same contract: POST /<resource>/bulk with { ids: number[],
// action: string, ...extra }. The backend (HandlesBulkActions trait) validates
// the action against a per-controller whitelist, scopes the ids to the active
// business type, and rejects the whole request if any id is out of scope.
//
// Financial bulk actions (bulk payment / bulk collection) use a dedicated
// endpoint per resource — POST /<resource>/<action> (e.g. /customers/bulk-collect,
// /suppliers/bulk-pay) — because the route itself names the action, so there is
// no action string to whitelist. Use bulkFinancial for those.
//
// Usage:
//   import { bulk, bulkFinancial } from '../utils/bulkApi.js'
//   const res = await bulk('products', selectedIds, 'delete')
//   const res = await bulkFinancial('customers', selectedIds, 'bulk-collect', { mode: 'full' })
//
// Returns the axios response on success; throws on failure (the caller catches
// and shows the message).

import api from '../api/client.js'

function asList(ids) {
  const list = Array.isArray(ids) ? ids : Array.from(ids || [])
  if (!list.length) throw new Error('No records selected.')
  return list
}

function buildRequestId(extra) {
  return extra.request_id || (
    typeof crypto !== 'undefined' && crypto.randomUUID
      ? crypto.randomUUID()
      : `${Date.now()}-${Math.random().toString(36).slice(2)}`
  )
}

/**
 * Perform a bulk action. `extra` may carry request_id (idempotency), fields,
 * strategy, target, value, status, preview, etc. When `request_id` is omitted
 * one is generated so a retry of the same logical action is idempotent.
 */
export async function bulk(resource, ids, action, extra = {}) {
  return api.post(`/${resource}/bulk`, {
    ids: asList(ids),
    action,
    request_id: buildRequestId(extra),
    ...extra,
  })
}

/**
 * Perform a financial bulk action on its dedicated endpoint
 * (POST /<resource>/<action>). The route path carries the action, so unlike
 * `bulk` no `action` field is sent (and none is validated server-side).
 * `extra` carries mode, amount, description, request_id, etc.
 */
export async function bulkFinancial(resource, ids, action, extra = {}) {
  return api.post(`/${resource}/${action}`, {
    ids: asList(ids),
    request_id: buildRequestId(extra),
    ...extra,
  })
}

/**
 * Convenience: bulk edit with a field/strategy payload.
 */
export function bulkEdit(resource, ids, fields, strategy = 'replace', extra = {}) {
  return bulk(resource, ids, 'edit', { fields, strategy, ...extra })
}

/**
 * Convenience: bulk move (assign a common foreign key).
 */
export function bulkMove(resource, ids, target, value, extra = {}) {
  return bulk(resource, ids, 'move', { target, value, ...extra })
}

/**
 * Convenience: bulk copy / duplicate.
 */
export function bulkCopy(resource, ids, extra = {}) {
  return bulk(resource, ids, 'copy', extra)
}

/**
 * Convenience: bulk restore (soft-deleted records).
 */
export function bulkRestore(resource, ids, extra = {}) {
  return bulk(resource, ids, 'restore', extra)
}

export default bulk
