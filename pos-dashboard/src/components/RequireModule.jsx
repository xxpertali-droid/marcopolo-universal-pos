import { Navigate } from 'react-router-dom'
import { useBusiness } from '../context/BusinessContext.jsx'
import { isModuleActive } from './admin/nav.js'

/**
 * Guards a vertical route by module flag. Complements the backend ModuleMiddleware
 * (which 403s the API): when a module is NOT enabled for the active business
 * type, a direct URL to its page is redirected to the dashboard instead of
 * rendering a page whose every request would be rejected.
 *
 * `module` mirrors the nav item's `module` key (tables, kitchen_display, recipes,
 * prescriptions, rooms, events, …). The backend remains the enforcement layer;
 * this is the client-side UX gate so hidden verticals are never reachable by URL.
 */
export default function RequireModule({ module, children }) {
  const { activeModules, loading } = useBusiness()

  // Wait for the business config to load so we never redirect on a stale default.
  if (loading) {
    return (
      <div className="min-h-[60vh] grid place-items-center">
        <div className="text-slate-400 text-sm">Loading…</div>
      </div>
    )
  }

  if (!isModuleActive(activeModules, module)) {
    return <Navigate to="/admin/dashboard" replace />
  }

  return children
}
