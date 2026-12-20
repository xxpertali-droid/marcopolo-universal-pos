import { useFontSize, FONT_SCALES } from '../i18n/FontSizeContext.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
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
    <div
      className={`hidden sm:flex items-center gap-1 rounded-xl ring-1 px-2.5 py-1.5 shadow-[0_1px_2px_rgba(16,14,46,0.04)] ${
        dark
          ? 'bg-white/10 ring-white/20'
          : 'bg-white ring-slate-200/80 hover:ring-slate-300'
      } transition-shadow`}
    >
      <span className={`text-xs font-semibold ${dark ? 'text-slate-200' : 'text-slate-500'}`}>
        {t('topbar.fontSize')}
      </span>
      <select
        value={scale}
        onChange={(e) => setScale(Number(e.target.value))}
        aria-label={t('topbar.fontSize')}
        className={`bg-transparent text-xs font-semibold outline-none ${
          dark ? 'text-slate-200' : 'text-slate-700'
        }`}
      >
        {FONT_SCALES.map((s) => (
          <option key={s.value} value={s.value} className="text-slate-800">
            {t(LABEL_KEYS[s.label])}
          </option>
        ))}
      </select>
      <Icon name="chevronDown" className={`h-3.5 w-3.5 ${dark ? 'text-slate-300' : 'text-slate-400'}`} />
    </div>
  )
}
