// Pure helpers that turn the dashboard's real `/stats` payload into KPI-tile
// figures. Kept free of React so the maths is unit-testable and the page stays
// a thin presentational layer.
//
// The backend's `weekly_sales` is ALWAYS a 7-entry, oldest→newest series
// (StatsController fills missing days with 0), so index 6 is today and index 5
// is yesterday. Nothing here invents data: when the series is absent or
// degenerate the helper returns `null` and the caller renders an em-dash.

/**
 * Day-over-day percentage change of today's value against yesterday's.
 *
 * Returns `null` when a percentage would be meaningless:
 *  - the series is missing / not an array,
 *  - there is no prior day to compare against,
 *  - yesterday was 0 (a ratio against zero is undefined, not "+∞%").
 *
 * @param {{ day?: string, value: number|string }[]|undefined} weeklySales
 * @returns {number|null} signed percentage, rounded to one decimal
 */
export function dayOverDayChange(weeklySales) {
  if (!Array.isArray(weeklySales) || weeklySales.length < 2) return null
  const today = Number(weeklySales[weeklySales.length - 1]?.value)
  const previous = Number(weeklySales[weeklySales.length - 2]?.value)
  if (!Number.isFinite(today) || !Number.isFinite(previous) || previous === 0) return null
  return Math.round(((today - previous) / previous) * 1000) / 10
}

/**
 * Format a signed percentage for display, e.g. `+12.4%` / `-3%` / `0%`.
 * The sign is always explicit so the direction is never ambiguous to a screen
 * reader or in a colour-blind palette.
 *
 * @param {number} pct
 * @returns {string}
 */
export function formatDelta(pct) {
  if (!Number.isFinite(pct)) return ''
  if (pct === 0) return '0%'
  const rounded = Math.abs(pct) % 1 === 0 ? Math.abs(pct) : Math.abs(pct).toFixed(1)
  return `${pct > 0 ? '+' : '−'}${rounded}%`
}

/**
 * Semantic tone for a delta. `up` / `down` / `flat`, or `null` when there is no
 * delta to show. Colour is applied by the caller from this tone so the palette
 * stays in one place.
 *
 * @param {number|null} pct
 * @returns {'up'|'down'|'flat'|null}
 */
export function deltaTone(pct) {
  if (!Number.isFinite(pct)) return null
  if (pct > 0) return 'up'
  if (pct < 0) return 'down'
  return 'flat'
}
