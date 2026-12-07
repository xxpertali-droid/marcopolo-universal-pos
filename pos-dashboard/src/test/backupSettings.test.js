import { describe, it, expect } from 'vitest'
import { normalizeSettings } from '../pages/admin/BackupRestorePage.jsx'

// The per-kind schedule configuration (Asia/Karachi): each kind has its own
// enabled flag + retention count with the fixed times from the product spec.
describe('backup schedule settings normalization', () => {
  it('fills defaults for an empty/missing payload', () => {
    const s = normalizeSettings(null)
    expect(s.timezone).toBe('Asia/Karachi')
    expect(s.scope).toBe('full')
    expect(s.schedules.daily).toEqual({ enabled: false, retention: 7, time: '02:00' })
    expect(s.schedules.weekly).toEqual({ enabled: false, retention: 4, time: '03:00' })
    expect(s.schedules.monthly).toEqual({ enabled: false, retention: 12, time: '04:00' })
  })

  it('preserves per-kind enabled + retention from the backend payload', () => {
    const s = normalizeSettings({
      scope: 'database',
      timezone: 'Asia/Karachi',
      schedules: {
        daily: { enabled: true, retention: 10, time: '02:00' },
        weekly: { enabled: false, retention: 2, time: '03:00' },
        monthly: { enabled: true, retention: 12, time: '04:00' },
      },
    })
    expect(s.scope).toBe('database')
    expect(s.schedules.daily).toEqual({ enabled: true, retention: 10, time: '02:00' })
    expect(s.schedules.weekly.enabled).toBe(false)
    expect(s.schedules.monthly.enabled).toBe(true)
  })

  it('falls back to defaults when a kind is missing or retention is invalid', () => {
    const s = normalizeSettings({
      schedules: { daily: { enabled: true, retention: 0 } }, // 0 -> default 7
    })
    expect(s.schedules.daily.retention).toBe(7)
    expect(s.schedules.daily.time).toBe('02:00')
    expect(s.schedules.weekly.retention).toBe(4)
    expect(s.schedules.monthly.retention).toBe(12)
    expect(s.scope).toBe('full') // invalid/absent scope -> full
  })

  it('defaults the retention counts to the product spec values', () => {
    const s = normalizeSettings({ schedules: {} })
    expect(s.schedules.daily.retention).toBe(7)
    expect(s.schedules.weekly.retention).toBe(4)
    expect(s.schedules.monthly.retention).toBe(12)
  })
})
