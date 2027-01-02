import { createContext, useContext, useEffect, useState, useCallback, useRef } from 'react'
import api from '../api/client.js'
import { createRealtimeClient } from '../api/realtime.js'
import { useAuth } from './AuthContext.jsx'
import { isSuperOwner, modulesForBusinessType, roleAtLeast } from '../utils/business.js'

// Single source of truth for the active business configuration:
//   - business_type    current vertical (retail, restaurant, pharmacy, …)
//   - business_types   map of selectable values from the backend
//   - active_modules   enabled vertical modules ({ tables: true, … })
//   - settings         the full /settings payload (tax rate, currency, …)
//   - configRevision   bumps on EVERY config change (module toggles, vertical
//                      switch, settings) so consumers can re-run dependent work
//   - realtimeStatus   'connecting' | 'online' | 'offline' for the WebSocket
//   - superOwner       whether the signed-in user is the platform owner
//   - canManageConfig  whether the signed-in user may change business config
//
// Components read from this context instead of each fetching /settings. The
// provider is resilient: if the request fails it still exposes safe defaults so
// the app never crashes when the API is unavailable (offline POS, etc.).
//
// Realtime: the provider subscribes to the install's private config channel.
// When an authorized admin changes configuration anywhere (module enable/
// disable, business-type switch, settings, module permissions), the backend
// pushes a fresh snapshot to every signed-in client, and this context applies
// it directly — the sidebar, POS, dashboards and gated menus update instantly,
// with no browser refresh and no polling.
const BusinessContext = createContext(null)

const INITIAL = {
  loading: true,
  businessType: '',
  businessTypes: {},
  activeModules: {},
  settings: null,
  configRevision: 0,
}

export function BusinessProvider({ children }) {
  const { user } = useAuth()
  const [state, setState] = useState(INITIAL)
  const [realtimeStatus, setRealtimeStatus] = useState('offline')

  // Kept stable so the subscription effect below never re-runs on identity.
  const realtimeRef = useRef(null)
  const prevRealtime = useRef('offline')

  // Apply a config snapshot (from GET /settings or a pushed realtime event).
  // businessKey changes ONLY when the vertical actually switches, so a page
  // keyed by it remounts (refetching scoped data) without a browser reload.
  const applySnapshot = useCallback((d) => {
    if (!d) return
    const bt = d.business_type || ''
    setState((prev) => {
      // Only a real vertical switch (an already-loaded type changing to a
      // different one) remounts scoped pages; the initial load and a
      // module/settings toggle within the same vertical do not.
      const switched = prev.businessType !== '' && bt !== prev.businessType
      return {
        loading: false,
        businessType: bt,
        businessTypes: d.business_types || prev.businessTypes || {},
        activeModules: d.active_modules || modulesForBusinessType(bt),
        settings: d,
        configRevision: prev.configRevision + 1,
        businessKey: switched ? bt : prev.businessKey,
      }
    })
  }, [])

  const load = useCallback(async () => {
    try {
      const r = await api.get('/settings')
      applySnapshot(r?.data?.data)
    } catch {
      // Keep defaults; callers fall back to showing the base POS / no filter.
      setState((s) => ({ ...s, loading: false }))
    }
  }, [applySnapshot])

  const reload = useCallback(() => load(), [load])

  // Load business config once the user is signed in (a token is present).
  // Never fires on the login screen.
  useEffect(() => {
    if (user) {
      // Stay in the loading state until the snapshot arrives when there is no
      // snapshot yet. Without this, a hard reload of a module-gated vertical
      // route (e.g. /admin/retail) briefly had loading=false with an empty
      // module map after auth resolved but before /settings returned, so
      // RequireModule redirected to the dashboard.
      setState((s) => (s.settings ? s : { ...s, loading: true }))
      load()
    } else {
      setState((s) => ({ ...s, loading: false }))
    }
  }, [user, load])

  // Realtime subscription: connect when signed in, tear down on logout.
  useEffect(() => {
    if (!user) {
      realtimeRef.current?.stop?.()
      realtimeRef.current = null
      prevRealtime.current = 'offline'
      setRealtimeStatus('offline')
      return
    }

    realtimeRef.current?.stop?.()
    realtimeRef.current = createRealtimeClient({
      onConfig: applySnapshot,
      onStatus: (s) => {
        setRealtimeStatus(s)
        // A reconnect means the socket dropped — re-fetch once so the UI never
        // shows stale config after an interruption (no polling needed).
        if (s === 'online' && prevRealtime.current === 'offline') {
          reload()
        }
        prevRealtime.current = s
      },
    })

    return () => {
      realtimeRef.current?.stop?.()
      realtimeRef.current = null
    }
  }, [user, applySnapshot, reload])

  const superOwner = isSuperOwner(user)
  // The signed-in user may change the business configuration (business type).
  // Admins and the super owner may; the business-type selector is intentionally
  // not restricted to the Super Owner at this stage (any admin may select /
  // change the active business type). Super-Owner-only pages (/admin/setup,
  // /admin/system-reset, /admin/backup-restore) remain gated by SuperOwnerRoute
  // at the router level, so relaxing this flag does not loosen those pages.
  const canManageConfig = !!user && roleAtLeast(user.role, 'admin')

  // A signed-in user with no snapshot yet is still loading the business config.
  // Keeping this true closes the render window between auth resolving and
  // /settings returning, so module-gated routes never redirect to the dashboard
  // on a hard reload.
  const loading = state.loading || (!!user && !state.settings)

  return (
    <BusinessContext.Provider
      value={{
        ...state,
        loading,
        businessName: state.settings?.business_name || 'MarcoPolo',
        realtimeStatus,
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
