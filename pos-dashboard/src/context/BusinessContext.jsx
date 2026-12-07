import { createContext, useContext, useEffect, useState, useCallback } from 'react'
import api from '../api/client.js'
import { useAuth } from './AuthContext.jsx'
import { isSuperOwner, modulesForBusinessType, roleAtLeast } from '../utils/business.js'

// Single source of truth for the active business configuration:
//   - business_type    current vertical (retail, restaurant, pharmacy, …)
//   - business_types   map of selectable values from the backend
//   - active_modules   enabled vertical modules ({ tables: true, … })
//   - settings         the full /settings payload (tax rate, currency, …)
//   - superOwner       whether the signed-in user is the platform owner
//   - canManageConfig  whether the signed-in user may change business config
//
// Components read from this context instead of each fetching /settings. The
// provider is resilient: if the request fails it still exposes safe defaults so
// the app never crashes when the API is unavailable (offline POS, etc.).
const BusinessContext = createContext(null)

export function BusinessProvider({ children }) {
  const { user } = useAuth()
  const [state, setState] = useState({
    loading: true,
    businessType: '',
    businessTypes: {},
    activeModules: {},
    settings: null,
  })

  const load = useCallback(async () => {
    try {
      const r = await api.get('/settings')
      const d = r?.data?.data || {}
      // Keep the RAW business_type so outbound requests send the value the
      // backend itself uses (e.g. `medical`), not a normalized alias.
      const bt = d.business_type || ''
      setState({
        loading: false,
        businessType: bt,
        businessTypes: d.business_types || {},
        activeModules: d.active_modules || modulesForBusinessType(bt),
        settings: d,
      })
    } catch {
      // Keep defaults; callers fall back to showing the base POS / no filter.
      setState((s) => ({ ...s, loading: false }))
    }
  }, [])

  // Load business config once the user is signed in (a token is present).
  // Never fires on the login screen.
  useEffect(() => {
    if (user) load()
    else setState((s) => ({ ...s, loading: false }))
  }, [user, load])

  const reload = useCallback(() => load(), [load])

  const superOwner = isSuperOwner(user)
  // The signed-in user may change the business configuration (business type).
  // Admins and the super owner may; the business-type selector is intentionally
  // not restricted to the Super Owner at this stage (any admin may select /
  // change the active business type). Super-Owner-only pages (/admin/setup,
  // /admin/system-reset, /admin/backup-restore) remain gated by SuperOwnerRoute
  // at the router level, so relaxing this flag does not loosen those pages.
  const canManageConfig = !!user && roleAtLeast(user.role, 'admin')

  return (
    <BusinessContext.Provider
      value={{
        ...state,
        superOwner,
        canManageConfig,
        reload,
      }}
    >
      {children}
    </BusinessContext.Provider>
  )
}

export function useBusiness() {
  return useContext(BusinessContext)
}
