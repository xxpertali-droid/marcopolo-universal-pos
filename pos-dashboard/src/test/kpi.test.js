import { describe, it, expect } from 'vitest'
import { dayOverDayChange, formatDelta, deltaTone } from '../utils/kpi.js'

// The backend always sends exactly 7 weekly_sales points (oldest → newest),
// filling missing days with 0. Index 6 is today, index 5 is yesterday.
const series = (values) => values.map((value, i) => ({ day: `D${i}`, value }))

describe('dayOverDayChange', () => {
  it('returns the signed percentage change of today vs yesterday', () => {
    // 100 -> 125 is +25%
    expect(dayOverDayChange(series([0, 0, 0, 0, 0, 100, 125]))).toBe(25)
  })

  it('returns a negative percentage when today is lower', () => {
    // 200 -> 150 is -25%
    expect(dayOverDayChange(series([0, 0, 0, 0, 0, 200, 150]))).toBe(-25)
  })

  it('rounds to one decimal place', () => {
    // 300 -> 301 is +0.333…% -> +0.3%
    expect(dayOverDayChange(series([0, 0, 0, 0, 0, 300, 301]))).toBe(0.3)
  })

  it('uses the LAST two entries regardless of series length', () => {
    expect(dayOverDayChange(series([999, 999, 50, 100]))).toBe(100)
  })

  it('returns null when yesterday was 0 (ratio against zero is undefined)', () => {
    expect(dayOverDayChange(series([0, 0, 0, 0, 0, 0, 125]))).toBeNull()
  })

  it('returns null for a missing or too-short series', () => {
    expect(dayOverDayChange(undefined)).toBeNull()
    expect(dayOverDayChange([])).toBeNull()
    expect(dayOverDayChange(series([100]))).toBeNull()
  })

  it('returns null when a value is not a finite number', () => {
    expect(dayOverDayChange([{ value: 10 }, { value: 'n/a' }])).toBeNull()
  })

  it('accepts numeric strings (JSON payloads)', () => {
    expect(dayOverDayChange([{ value: '80' }, { value: '100' }])).toBe(25)
  })
})

describe('formatDelta', () => {
  it('always shows an explicit sign', () => {
    expect(formatDelta(12.4)).toBe('+12.4%')
    expect(formatDelta(-3)).toBe('−3%')
  })

  it('drops the decimal when the value is whole', () => {
    expect(formatDelta(25)).toBe('+25%')
  })

  it('renders zero without a sign', () => {
    expect(formatDelta(0)).toBe('0%')
  })

  it('returns an empty string for non-finite input', () => {
    expect(formatDelta(NaN)).toBe('')
    expect(formatDelta(null)).toBe('')
  })
})

describe('deltaTone', () => {
  it('maps sign to a semantic tone', () => {
    expect(deltaTone(1)).toBe('up')
    expect(deltaTone(-1)).toBe('down')
    expect(deltaTone(0)).toBe('flat')
  })

  it('returns null when there is no delta', () => {
    expect(deltaTone(null)).toBeNull()
    expect(deltaTone(undefined)).toBeNull()
  })
})
