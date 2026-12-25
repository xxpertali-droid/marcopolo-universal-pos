import { useFontSize, FONT_SCALES } from '../i18n/FontSizeContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import SelectMenu from './SelectMenu.jsx'
import { Icon } from '../icons.jsx'

const LABEL_KEYS = {
  small: 'topbar.fontSmall',
  default: 'topbar.fontDefault',
  large: 'topbar.fontLarge',
  xlarge: 'topbar.fontXLarge',
}

/**
 * Compact font-size picker shown in the admin Topbar and the POS header.
 * Scaling the root <html> font-size (rem-based utilities) resizes the whole UI.
 */
export default function FontSizeControl({ dark = false }) {
  const { scale, setScale } = useFontSize()
  const { t } = useLocale()

  return (
    <div className="hidden sm:flex items-center gap-1.5">
      <span className={`text-xs font-semibold ${dark ? 'text-slate-200' : 'text-slate-500'}`}>
        {t('topbar.fontSize')}
      </span>
      <SelectMenu
        value={String(scale)}
        onChange={(v) => setScale(Number(v))}
        label={t('topbar.fontSize')}
        tone={dark ? 'dark' : 'light'}
        options={FONT_SCALES.map((s) => ({ value: String(s.value), label: t(LABEL_KEYS[s.label]) }))}
        leading={<Icon name="type" className={`h-4 w-4 ${dark ? 'text-slate-200' : 'text-navy'}`} />}
      />
    </div>
  )
}
