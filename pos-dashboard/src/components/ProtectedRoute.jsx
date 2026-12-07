import { Navigate, Outlet } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { homePath } from '../utils/home.js'
import { canAccessRoles } from '../utils/business.js'

/**
 * Guards a route: unauthenticated users are sent to /login. `roles` restricts
 * access to the given roles (hierarchy-aware, so the super owner also passes an
 * `['admin']` guard); anyone else is sent to their own home route.
 */
export default function ProtectedRoute({ roles, children }) {
  const { user, loading } = useAuth()

  if (loading) {
    return (
      <div className="min-h-screen grid place-items-center bg-[#f4f5f7]">
        <div className="text-slate-500 text-sm">Loading…</div>
      </div>
    )
  }

  if (!user) return <Navigate to="/login" replace />
  if (roles && !canAccessRoles(user.role, roles)) return <Navigate to={homePath(user)} replace />

  return children ?? <Outlet />
}
