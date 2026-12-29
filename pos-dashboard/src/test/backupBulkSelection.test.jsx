import { describe, it, expect, beforeEach, vi } from 'vitest'
import { render, screen, waitFor, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import userEvent from '@testing-library/user-event'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import BackupRestorePage from '../pages/admin/BackupRestorePage.jsx'

const { api } = vi.hoisted(() => ({
  api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))
vi.mock('../api/client.js', () => ({
  default: api,
  getToken: () => 'test-token',
  setToken: () => {},
}))

// BusinessContext: admin can manage config (shows delete actions).
vi.mock('../context/BusinessContext.jsx', () => ({
  useBusiness: () => ({ canManageConfig: true }),
}))

const wrap = (ui) => render(<MemoryRouter><LocaleProvider>{ui}</LocaleProvider></MemoryRouter>)

const items = [
  { id: 1, filename: 'backup-manual-20261201.zip', type: 'manual', scope: 'full', size_bytes: 1000, status: 'completed', created_at: '2026-12-01T10:00:00Z' },
  { id: 2, filename: 'backup-manual-20261202.zip', type: 'manual', scope: 'full', size_bytes: 2000, status: 'completed', created_at: '2026-12-02T10:00:00Z' },
]

beforeEach(() => {
  api.get.mockReset()
  api.post.mockReset()
  api.put.mockReset()
  api.delete.mockReset()
  api.get.mockResolvedValue({
    data: {
      data: {
        items,
        stats: { count: 2, completed: 2, failed: 0, total_bytes: 3000 },
        settings: { scope: 'full', timezone: 'Asia/Karachi', schedules: {} },
      },
    },
  })
  api.post.mockResolvedValue({ data: { success: true, data: { processed: 2, failed: 0, skipped: [], errors: [] } } })
})

describe('BackupRestorePage bulk selection', () => {
  it('renders a checkbox per backup plus a select-all header checkbox', async () => {
    wrap(<BackupRestorePage />)
    await screen.findByText('backup-manual-20261201.zip')
    // 2 row checkboxes + 1 header = 3 bulk checkboxes (the page also has 3
    // schedule-enabled checkboxes in the settings card, so assert by label).
    expect(screen.getAllByLabelText('Select row')).toHaveLength(2)
    expect(screen.getAllByLabelText('Select all')).toHaveLength(1)
  })

  it('reveals the bulk toolbar once a backup is selected', async () => {
    wrap(<BackupRestorePage />)
    await screen.findByText('backup-manual-20261201.zip')
    expect(screen.queryByRole('toolbar')).not.toBeInTheDocument()

    await userEvent.click(screen.getAllByLabelText('Select row')[0]) // first row
    expect(await screen.findByText('1 selected')).toBeInTheDocument()
  })

  it('bulk-deletes the selected backups via POST /backups/bulk after confirmation', async () => {
    wrap(<BackupRestorePage />)
    await screen.findByText('backup-manual-20261201.zip')

    // Select all (header checkbox).
    await userEvent.click(screen.getAllByLabelText('Select all')[0])
    expect(await screen.findByText('2 selected')).toBeInTheDocument()

    const toolbar = screen.getByRole('toolbar')
    await userEvent.click(within(toolbar).getByRole('button', { name: 'Delete' }))
    const dialog = await screen.findByRole('alertdialog')
    expect(api.post).not.toHaveBeenCalled()

    await userEvent.click(within(dialog).getByRole('button', { name: 'Delete' }))
    await waitFor(() => {
      expect(api.post).toHaveBeenCalledWith(
        '/backups/bulk',
        expect.objectContaining({ ids: [1, 2], action: 'delete' })
      )
    })
  })
})
