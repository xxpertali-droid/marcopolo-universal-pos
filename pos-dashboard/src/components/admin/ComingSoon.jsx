import { Icon } from '../../icons.jsx'
import { Card } from '../ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'

/**
 * Placeholder for modules that are not implemented yet. Clearly marks the
 * feature as coming soon — never fakes functionality.
 */
export default function ComingSoon({ title, description }) {
  const { t } = useLocale()
  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-xl font-bold text-slate-900">{title}</h1>
        <p className="text-sm text-slate-500 mt-0.5">
          {description || t('comingSoon.notImplemented')}
        </p>
      </div>

      <Card className="grid place-items-center py-20 text-center">
        <span className="flex h-16 w-16 items-center justify-center rounded-2xl bg-navy-50 text-navy">
          <Icon name="settings" className="h-8 w-8" />
        </span>
        <h2 className="mt-5 text-lg font-semibold text-slate-800">{t('comingSoon.title')}</h2>
        <p className="mt-1 max-w-sm text-sm text-slate-500">
          {t('comingSoon.body', { title })}
        </p>
        <span className="mt-5 rounded-full bg-crimson-100 px-3 py-1 text-xs font-semibold uppercase tracking-wide text-crimson-700">
          {t('comingSoon.planned')}
        </span>
      </Card>
    </div>
  )
}
