import { describe, it, expect } from 'vitest'
import { formatDate, formatDateTime, formatTime, parseDate } from '../utils/date.js'

describe('date helpers', () => {
  it('formatDate renders a readable date containing the month and year', () => {
    const out = formatDate('2026-12-07', { month: 'short', day: 'numeric', year: 'numeric' })
    expect(out).toContain('Dec')
    expect(out).toContain('2026')
  })

  it('formatDate accepts a Date object', () => {
    const out = formatDate(new Date(2026, 11, 7), { month: 'short', day: 'numeric', year: 'numeric' })
    expect(out).toContain('Dec')
    expect(out).toContain('2026')
  })

  it('formatDateTime renders date and time together', () => {
    const out = formatDateTime('2026-12-07T10:30:00', {
      month: 'short', day: 'numeric', year: 'numeric',
      hour: 'numeric', minute: '2-digit',
    })
    expect(out).toContain('Dec')
    expect(out).toContain('2026')
    expect(out.length).toBeGreaterThan(5)
  })

  it('formatTime renders a non-empty time string', () => {
    const out = formatTime('2026-12-07T10:30:00', { hour: 'numeric', minute: '2-digit' })
    expect(out.length).toBeGreaterThan(0)
  })

  it('parseDate returns a Date for valid input and null for invalid', () => {
    expect(parseDate('2026-12-07')).toBeInstanceOf(Date)
    expect(parseDate('not-a-date')).toBeNull()
    expect(parseDate('')).toBeNull()
    expect(parseDate(null)).toBeNull()
    expect(parseDate(undefined)).toBeNull()
  })

  it('returns the empty fallback for invalid, null and empty input (never throws)', () => {
    expect(formatDate('not-a-date')).toBe('')
    expect(formatDate('')).toBe('')
    expect(formatDate(null)).toBe('')
    expect(formatDate(undefined)).toBe('')
    expect(formatDateTime('not-a-date')).toBe('')
    expect(formatTime('not-a-date')).toBe('')
  })
})
