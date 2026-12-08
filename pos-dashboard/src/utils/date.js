// Shared date/time formatting helpers for the POS dashboard.
//
// All formatters default to the `en-PK` locale so output is deterministic and
// independent of the host runtime locale. Each helper is defensive: it never
// throws, and returns an empty string for null/undefined/empty or invalid
// input instead of a broken date. Existing call sites that need a custom
// fallback (e.g. '—') keep their own guard and only delegate the formatting.

const DEFAULT_LOCALE = 'en-PK'
const FALLBACK = ''

// Normalize any accepted value (ISO string, timestamp, or Date) into a valid
// Date, or null when it cannot be parsed. Empty values and invalid dates are
// treated as "no date" rather than coerced into epoch/Invalid Date.
function toDate(value) {
  if (value === null || value === undefined || value === '') return null
  const d = value instanceof Date ? value : new Date(value)
  return Number.isNaN(d.getTime()) ? null : d
}

/**
 * Parse a date-like value into a `Date`, or `null` for invalid/empty input.
 * @param {*} value - ISO string, timestamp, or Date.
 * @returns {Date|null}
 */
export function parseDate(value) {
  return toDate(value)
}

/**
 * Format a date only, e.g. "7 Dec 2026". Locale defaults to `en-PK`.
 * @param {*} value - date-like value.
 * @param {Intl.DateTimeFormatOptions} [opts] - optional format options.
 * @returns {string}
 */
export function formatDate(value, opts = {}) {
  const d = toDate(value)
  if (!d) return FALLBACK
  try {
    return d.toLocaleDateString(DEFAULT_LOCALE, opts)
  } catch {
    return FALLBACK
  }
}

/**
 * Format a date and time together, e.g. "7 Dec 2026, 3:30 pm".
 * @param {*} value - date-like value.
 * @param {Intl.DateTimeFormatOptions} [opts] - optional format options.
 * @returns {string}
 */
export function formatDateTime(value, opts = {}) {
  const d = toDate(value)
  if (!d) return FALLBACK
  try {
    return d.toLocaleString(DEFAULT_LOCALE, opts)
  } catch {
    return FALLBACK
  }
}

/**
 * Format a time only, e.g. "3:30 pm".
 * @param {*} value - date-like value.
 * @param {Intl.DateTimeFormatOptions} [opts] - optional format options.
 * @returns {string}
 */
export function formatTime(value, opts = {}) {
  const d = toDate(value)
  if (!d) return FALLBACK
  try {
    return d.toLocaleTimeString(DEFAULT_LOCALE, opts)
  } catch {
    return FALLBACK
  }
}
