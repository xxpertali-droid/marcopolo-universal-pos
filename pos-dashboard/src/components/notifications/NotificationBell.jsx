import { useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useNotifications } from '../../hooks/useNotifications.js'

const timeAgo = (iso, t) => {
  if (!iso) return ''
  const s = Math.max(0, (Date.now() - new Date(iso).getTime()) / 1000)
  if (s < 60) return t('notif.justNow')
  if (s < 3600) return t('notif.minutesShort', { n: Math.floor(s / 60) })
  if (s < 86400) return t('notif.hoursShort', { n: Math.floor(s / 3600) })
  return t('notif.daysShort', { n: Math.floor(s / 86400) })
}

export default function NotificationBell({ dark = false }) {
  const { t } = useLocale()
  const navigate = useNavigate()
  const [open, setOpen] = useState(false)
  const { unreadCount, recent, refresh, markRead, markAllRead } = useNotifications()
  const panelRef = useRef(null)

  const openItem = (n) => {
    setOpen(false)
    if (!n.read) markRead(n.id)
    const url = n.data?.target_url
    if (url) navigate(url)
  }

  return (
    <div className="relative" ref={panelRef}>
      <button
        onClick={() => { setOpen((o) => !o); if (!open) refresh() }}
        className={`relative rounded-lg p-2 transition ${dark ? 'text-slate-300 hover:bg-white/10 hover:text-white' : 'text-slate-500 hover:bg-slate-100'}`}
        aria-label={t('topbar.notifications')}
      >
        <Icon name="bell" className="h-5 w-5" />
        {unreadCount > 0 ? (
          <span className="absolute -end-0.5 -top-0.5 flex h-4 min-w-4 items-center justify-center rounded-full bg-crimson px-1 text-[9px] font-bold text-white">
            {unreadCount > 99 ? '99+' : unreadCount}
          </span>
        ) : (
          <span className="absolute end-1.5 top-1.5 h-2 w-2 rounded-full bg-slate-200" />
        )}
      </button>

      {open && (
        <>
          <div className="fixed inset-0 z-10" onClick={() => setOpen(false)} />
          <div className="absolute end-0 top-11 z-20 w-80 rounded-xl bg-white shadow-xl ring-1 ring-slate-200 overflow-hidden">
            <div className="flex items-center justify-between px-3 py-2.5 border-b border-slate-100">
              <p className="text-sm font-semibold text-slate-800">{t('topbar.notifications')}</p>
              {unreadCount > 0 && (
                <button onClick={markAllRead} className="text-xs font-medium text-navy hover:underline">
                  {t('notif.markAll')}
                </button>
              )}
            </div>
            <div className="max-h-80 overflow-y-auto">
              {recent.length === 0 ? (
                <p className="px-3 py-8 text-center text-xs text-slate-400">{t('topbar.caughtUp')}</p>
              ) : (
                recent.map((n) => (
                  <button
                    key={n.id}
                    onClick={() => openItem(n)}
                    className={`w-full text-start px-3 py-2.5 hover:bg-slate-50 border-b border-slate-50 ${n.read ? '' : 'bg-navy-50/60'}`}
                  >
                    <div className="flex items-start gap-2">
                      <span className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${n.read ? 'bg-slate-200' : 'bg-crimson'}`} />
                      <div className="min-w-0">
                        <p className="text-xs font-semibold text-slate-800">{n.title}</p>
                        {n.message && <p className="text-[11px] text-slate-500 truncate">{n.message}</p>}
                        <p className="text-[10px] text-slate-400 mt-0.5">{timeAgo(n.created_at, t)}</p>
                      </div>
                    </div>
                  </button>
                ))
              )}
            </div>
            <button
              onClick={() => { setOpen(false); navigate('/admin/notifications') }}
              className="w-full py-2 text-center text-xs font-semibold text-navy hover:bg-slate-50 border-t border-slate-100"
            >
              {t('notif.viewAll')}
            </button>
          </div>
        </>
      )}
    </div>
  )
}
