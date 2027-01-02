import { Navigate } from 'react-router-dom'
import { useAuth } from '../context/AuthContext.jsx'
import { homePath } from '../utils/home.js'
import { Spinner } from './ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'

/**
 * "/" entry point: redirects to the role-appropriate home screen.
 */
export default function HomeRedirect() {
  const { user, loading } = useAuth()
  const { t } = useLocale()
  if (loading) {
    return (
      <div className="min-h-screen grid place-items-center bg-[#f4f5f7]">
        <span className="inline-flex items-center gap-2 text-sm text-slate-500">
          <Spinner className="h-4 w-4" /> {t('common.loading')}
        </span>
      </div>
    )
  }
  return <Navigate to={homePath(user)} replace />
}
