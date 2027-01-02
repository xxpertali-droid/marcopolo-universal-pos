import { Component } from 'react'
import { useLocale } from '../i18n/LocaleContext.jsx'

// Bridge the hook into the class boundary: the class renders a functional
// fallback that reads the active locale so the error screen translates.
function ErrorFallback({ onReset }) {
  const { t } = useLocale()
  return (
    <div
      className="min-h-screen bg-[#f4f5f7] flex items-center justify-center p-6"
      role="alert"
    >
      <div className="max-w-md w-full bg-white rounded-2xl shadow-card ring-1 ring-slate-200/70 p-8 text-center">
        <span className="mx-auto flex h-14 w-14 items-center justify-center rounded-2xl bg-crimson-50 text-3xl" aria-hidden="true">
          ⚠️
        </span>
        <h1 className="mt-4 text-lg font-bold text-slate-900">{t('appError.somethingWentWrong')}</h1>
        <p className="mt-1.5 text-sm text-slate-500 leading-relaxed">
          {t('appError.errorMessage')}
        </p>
        <div className="mt-6 flex flex-col sm:flex-row gap-2 justify-center">
          <button
            onClick={onReset}
            className="rounded-xl bg-navy px-5 py-2.5 text-sm font-semibold text-white hover:bg-navy-700 transition"
          >
            {t('appError.tryAgain')}
          </button>
          <button
            onClick={() => {
              if (window.location.pathname !== '/') window.location.assign('/')
              else window.location.reload()
            }}
            className="rounded-xl border border-slate-200 px-5 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50 transition"
          >
            {t('appError.backToHome')}
          </button>
        </div>
      </div>
    </div>
  )
}

/**
 * Root error boundary.
 *
 * Catches any render error AND any failed dynamic-import (a lazy route chunk
 * that didn't load — a transient network drop on a cold first visit would
 * otherwise throw out of <Suspense> and white-screen the whole app).
 *
 * - Renders a recoverable, friendly screen instead of a blank page.
 * - t("appError.tryAgain") reloads the page; on a code-split route this re-requests the
 *   chunk rather than leaving the user stuck.
 * - The boundary itself never throws, so an error in the fallback cannot
 *   cascade into a second white screen.
 */
export default class AppErrorBoundary extends Component {
  constructor(props) {
    super(props)
    this.state = { error: null, key: 0 }
  }

  static getDerivedStateFromError(error) {
    return { error }
  }

  componentDidCatch(error, info) {
    // Never crash the app on a fallback error; surface to the console for
    // diagnostics but keep the boundary alive. Note: `t` is NOT in scope here
    // (it is a hook, usable only inside components), so log a plain message —
    // calling t() here would throw a ReferenceError and white-screen the app.
    try {
      console.error('[AppErrorBoundary] caught render error:', error, info?.componentStack || '')
    } catch {
      /* console unavailable — ignore */
    }
  }

  reset = () => {
    // Bump the key so the subtree remounts fresh (re-requesting any lazy chunk),
    // then clear the error so children render again.
    this.setState((s) => ({ error: null, key: s.key + 1 }))
  }

  render() {
    if (!this.state.error) return this.props.children

    return (
      <ErrorFallback key={this.state.key} onReset={this.reset} />
    )
  }
}
