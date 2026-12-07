import { Navigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { homePath } from '../utils/home.js'

/**
 * "/" entry point: redirects to the role-appropriate home screen.
 */
export default function HomeRedirect() {
  const { user, loading } = useAuth()
  if (loading) {
    return (
      <div className="min-h-screen grid place-items-center bg-[#f4f5f7]">
        <div className="text-slate-500 text-sm">Loading…</div>
      </div>
    )
  }
  return <Navigate to={homePath(user)} replace />
}
