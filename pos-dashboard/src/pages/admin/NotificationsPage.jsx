import { useCallback, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import api from '../../api/client.js'
import { Card, PageHeader, EmptyState, thCls, tdCls, PrimaryBtn, GhostBtn } from '../../components/ui.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useNotifications } from '../../hooks/useNotifications.js'
import { formatDateTime } from '../../utils/date.js'
import { readClientPrefs, writeClientPrefs, requestBrowserPermission } from '../../utils/notify.js'

const TYPE_OPTIONS = ['sale', 'refund', 'expense', 'payment', 'purchase', 'register', 'low_stock', 'expiry', 'user']
const TYPE_LABELS = {
  sale: 'Sales', refund: 'Refunds', expense: 'Expenses', payment: 'Payments',
  purchase: 'Purchases', register: 'Cash Register', low_stock: 'Low Stock', expiry: 'Expiry', user: 'Users', system: 'System',
}

// Map a concrete notification type to its preference-category key. The backend
// stores preferences per CATEGORY (NotificationService::TYPES), e.g. the single
// types `sale` and `refund` both live under the `sales` category — so a type's
// checkbox must read/write `prefs[category]`, not `prefs[type]`. Without this,
// only categories whose key happens to equal a type name (register, low_stock,
// expiry) ever appear checked, and toggling the rest silently no-ops because the
// backend drops the unknown key.
const TYPE_TO_PREF = {
  sale: 'sales', refund: 'sales',
  purchase: 'purchases',
  payment: 'payments',
  expense: 'expenses',
  register: 'register',
  low_stock: 'low_stock',
  expiry: 'expiry',
  user: 'users',
}

export default function NotificationsPage() {
  const { t } = useLocale()
  const navigate = useNavigate()
  const { prefs, setPreference, unreadCount, markAllRead, clearAll, markRead } = useNotifications()
  const [items, setItems] = useState([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [filter, setFilter] = useState('all') // all | unread | read
  const [type, setType] = useState('')
  const [page, setPage] = useState(1)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [clientPrefs, setClientPrefs] = useState(readClientPrefs)
  const [perm, setPerm] = useState('')

  const load = useCallback(async (p) => {
    setLoading(true)
    try {
      const params = { page: p, per_page: 15 }
      if (filter !== 'all') params.read = filter
      if (type) params.type = type
      const r = await api.get('/notifications', { params })
      setItems(r.data.data.items)
      setMeta(r.data.data.meta)
      setError('')
    } catch (e) { setError(e.response?.data?.message || t('notif.loadError')) } finally { setLoading(false) }
  }, [filter, type, t])

  useEffect(() => { load(page) }, [load, page])
  useEffect(() => {
    setPerm(typeof Notification === 'undefined' ? 'unsupported' : Notification.permission)
    setClientPrefs(readClientPrefs())
  }, [])

  const toggleType = async (key) => { const prefKey = TYPE_TO_PREF[key]; await setPreference(prefKey, !prefs[prefKey]) }
  const toggleClient = (key) => setClientPrefs(writeClientPrefs({ [key]: !clientPrefs[key] }))
  const enableBrowser = async () => { const p = await requestBrowserPermission(); setPerm(p); if (p === 'granted') toggleClient('browser') }

  const openItem = (n) => {
    if (!n.read) { markRead(n.id); setItems((xs) => xs.map((x) => (x.id === n.id ? { ...x, read: true } : x))) }
    const url = n.data?.target_url
    if (url) navigate(url)
  }

  const goto = (p) => { if (p >= 1 && p <= meta.last_page) setPage(p) }

  const dateStr = (iso) => (iso ? formatDateTime(iso, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' }) : '')

  return (
    <div className="space-y-6">
      <PageHeader title={t('notif.title')} subtitle={`${unreadCount} ${t('notif.unread')}`}>
        {unreadCount > 0 && <GhostBtn onClick={markAllRead}>{t('notif.markAll')}</GhostBtn>}
        {items.length > 0 && <GhostBtn onClick={clearAll}>{t('notif.clearAll')}</GhostBtn>}
      </PageHeader>

      {error && <div className="bg-crimson-50 text-crimson-700 rounded-xl px-4 py-3 text-sm">{error}</div>}

      {/* Filters */}
      <div className="flex flex-wrap items-center gap-3">
        {['all', 'unread', 'read'].map((f) => (
          <button key={f} onClick={() => { setFilter(f); setPage(1) }}
            className={`rounded-lg px-3 py-1.5 text-sm font-medium transition ${filter === f ? 'bg-navy text-white' : 'bg-white text-slate-500 ring-1 ring-slate-200 hover:text-slate-800'}`}>
            {f === 'all' ? t('notif.all') : f === 'unread' ? t('notif.unread') : t('notif.read')}
          </button>
        ))}
        <select value={type} onChange={(e) => { setType(e.target.value); setPage(1) }}
          className="rounded-lg border border-slate-200 bg-white px-3 py-1.5 text-sm outline-none focus:border-navy">
          <option value="">{t('notif.allTypes')}</option>
          {TYPE_OPTIONS.map((tp) => <option key={tp} value={tp}>{TYPE_LABELS[tp] || tp}</option>)}
        </select>
      </div>

      {/* Preferences */}
      <Card className="p-5">
        <p className="text-sm font-semibold text-slate-800 mb-3">{t('notif.prefs')}</p>
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3">
          {Object.entries(TYPE_LABELS).filter(([k]) => k !== 'system').map(([k, label]) => (
            <label key={k} className="flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" checked={!!prefs[TYPE_TO_PREF[k]]} onChange={() => toggleType(k)} className="h-4 w-4 rounded" />
              {label}
            </label>
          ))}
        </div>
        <div className="mt-4 pt-4 border-t border-slate-100 grid grid-cols-1 sm:grid-cols-2 gap-3">
          <label className="flex items-center gap-2 text-sm text-slate-600">
            <input type="checkbox" checked={clientPrefs.sound} onChange={() => toggleClient('sound')} className="h-4 w-4 rounded" />
            {t('notif.sound')}
          </label>
          <div className="flex items-center gap-2">
            <label className="flex items-center gap-2 text-sm text-slate-600">
              <input type="checkbox" checked={clientPrefs.browser} disabled={perm !== 'granted'} onChange={() => toggleClient('browser')} className="h-4 w-4 rounded" />
              {t('notif.browser')}
            </label>
            {perm === 'granted' ? null : perm === 'unsupported'
              ? <span className="text-xs text-slate-400">{t('notif.browserUnsupported')}</span>
              : <button onClick={enableBrowser} className="text-xs font-semibold text-navy hover:underline">{t('notif.enable')}</button>}
          </div>
        </div>
      </Card>

      {/* List */}
      <Card className="overflow-hidden">
        {loading ? (
          <p className="px-5 py-10 text-center text-sm text-slate-400">{t('common.loading')}</p>
        ) : items.length === 0 ? (
          <EmptyState label={t('notif.empty')} />
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead>
                <tr className="border-b border-slate-100 bg-slate-50/60">
                  <th className={thCls}>{t('common.status')}</th>
                  <th className={thCls}>{t('notif.title')}</th>
                  <th className={thCls}>{t('notif.message')}</th>
                  <th className={thCls}>{t('notif.category')}</th>
                  <th className={thCls}>{t('notif.date')}</th>
                  <th className={`${thCls} text-right`}>{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {items.map((n) => (
                  <tr key={n.id} className={`hover:bg-slate-50 ${n.read ? '' : 'bg-navy-50/50'}`}>
                    <td className={tdCls}>
                      <span className={`inline-block h-2 w-2 rounded-full ${n.read ? 'bg-slate-200' : 'bg-crimson'}`} />
                    </td>
                    <td className={`${tdCls} font-semibold ${n.read ? 'text-slate-600' : 'text-navy'}`}>{n.title}</td>
                    <td className={`${tdCls} text-slate-500 max-w-xs`}>{n.message}</td>
                    <td className={tdCls}><span className="rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold uppercase text-slate-500">{TYPE_LABELS[n.type] || n.type}</span></td>
                    <td className={`${tdCls} text-slate-500`}>{dateStr(n.created_at)}</td>
                    <td className={`${tdCls} text-right whitespace-nowrap`}>
                      <button onClick={() => openItem(n)} className="text-xs font-semibold text-navy hover:underline mr-3">{t('notif.open')}</button>
                      {!n.read && <button onClick={() => { markRead(n.id); setItems((xs) => xs.map((x) => (x.id === n.id ? { ...x, read: true } : x))) }} className="text-xs text-slate-500 hover:underline mr-3">{t('notif.markRead')}</button>}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {meta.last_page > 1 && (
        <div className="flex items-center justify-end gap-2 text-sm">
          <button onClick={() => goto(page - 1)} disabled={page <= 1} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.prev')}</button>
          <span className="text-slate-500">{t('common.page')} {meta.current_page} / {meta.last_page}</span>
          <button onClick={() => goto(page + 1)} disabled={page >= meta.last_page} className="rounded-lg bg-white ring-1 ring-slate-200 px-3 py-1.5 text-slate-600 disabled:opacity-40">{t('common.next')}</button>
        </div>
      )}
    </div>
  )
}
