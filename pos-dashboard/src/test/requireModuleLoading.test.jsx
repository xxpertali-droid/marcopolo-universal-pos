import { describe, it, expect, vi } from 'vitest'
import { render, screen, waitFor, act } from '@testing-library/react'
import { MemoryRouter, Routes, Route } from 'react-router-dom'
import { AuthProvider } from '../context/AuthContext.jsx'
import { BusinessProvider } from '../context/BusinessContext.jsx'
import { LocaleProvider } from '../i18n/LocaleContext.jsx'
import { FontSizeProvider } from '../i18n/FontSizeContext.jsx'
import RequireModule from '../components/RequireModule.jsx'
import ProtectedRoute from '../components/ProtectedRoute.jsx'

// Regression: on a hard reload of a module-gated vertical route, RequireModule
// used to see loading=false with an empty module map (after /auth/me resolved
// but before /settings returned) and redirect to /admin/dashboard. The business
// provider must stay loading until the snapshot arrives.
const h = vi.hoisted(() => {
  let resolveSettings
  const settingsPromise = new Promise((res) => { resolveSettings = res })
  return { settingsPromise, resolveSettings: (v) => resolveSettings(v) }
})

vi.mock('../api/client.js', () => {
  const getToken = () => 'test-token'
  return {
    default: {
      get: vi.fn((url) => {
        if (url === '/auth/me') {
          return Promise.resolve({ data: { data: { user: { id: 1, name: 'Owner', role: 'super_owner', is_super_owner: true } } } })
        }
        if (url === '/settings') return h.settingsPromise
        return Promise.resolve({ data: { data: {} } })
      }),
    },
    getToken,
    setToken: () => {},
  }
})

function renderRoute() {
  return render(
    <LocaleProvider>
      <FontSizeProvider>
        <AuthProvider>
          <BusinessProvider>
            <MemoryRouter initialEntries={['/admin/retail']}>
              <Routes>
                <Route
                  path="/admin/retail"
                  element={
                    <ProtectedRoute roles={['admin']}>
                      <RequireModule module="retail_store"><div>Retail page</div></RequireModule>
                    </ProtectedRoute>
                  }
                />
                <Route path="/admin/dashboard" element={<div>Dashboard page</div>} />
              </Routes>
            </MemoryRouter>
          </BusinessProvider>
        </AuthProvider>
      </FontSizeProvider>
    </LocaleProvider>,
  )
}

describe('RequireModule loading gate (regression)', () => {
  it('does not redirect to the dashboard while the business snapshot is still loading', async () => {
    renderRoute()

    // Auth resolves first; /settings is still pending. The route must wait.
    await waitFor(() => expect(screen.queryByText('Dashboard page')).toBeNull())
    expect(screen.queryByText('Retail page')).toBeNull()

    // Snapshot arrives with the retail_store module active -> the page renders.
    await act(async () => {
      h.resolveSettings({ data: { data: { business_type: 'retail', active_modules: { retail_store: true } } } })
    })
    expect(await screen.findByText('Retail page')).toBeTruthy()
    expect(screen.queryByText('Dashboard page')).toBeNull()
  })
})
