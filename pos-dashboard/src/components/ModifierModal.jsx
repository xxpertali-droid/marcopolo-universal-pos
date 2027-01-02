import { useEffect, useState } from 'react'
import api from '../api/client.js'
import { PrimaryBtn, GhostBtn, fmt, ErrorBanner } from './ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { useCurrency } from '../utils/currency.js'


// Product option (modifier) picker shown when a cashier adds a product that has
// modifier groups attached (e.g. required "Size"). Required groups must have a
// valid selection before the item can be added; the chosen options are returned
// to the caller and carried on the cart line so the backend validates them.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

export default function ModifierModal({ product, onClose, onConfirm }) {
  useCurrency()
  const { t } = useLocale()
  const [groups, setGroups] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [sel, setSel] = useState({}) // groupId -> [optionId, ...]

  useEffect(() => {
    let live = true
    setLoading(true)
    api.get(`/products/${product.id}/modifiers`)
      .then((r) => {
        if (!live) return
        const gs = toList(r.data?.data)
        setGroups(gs)
        // Pre-select default options (a default makes the group non-empty).
        const initial = {}
        gs.forEach((g) => {
          const def = (g.options || []).filter((o) => o.is_default).map((o) => o.id)
          if (def.length) initial[g.id] = def
        })
        setSel(initial)
        setError('')
      })
      .catch((e) => { if (live) setError(e.response?.data?.message || t('modifierModal.couldNotLoadOptions')) })
      .finally(() => { if (live) setLoading(false) })
    return () => { live = false }
  }, [product.id, t])

  const minFor = (g) => (g.is_required ? Math.max(1, Number(g.min_selections) || 1) : Number(g.min_selections) || 0)
  const maxFor = (g) => (g.max_selections === null || g.max_selections === '' ? null : Number(g.max_selections))
  const countFor = (g) => (sel[g.id] || []).length

  const toggle = (g, oid) => {
    setSel((s) => {
      const cur = s[g.id] || []
      const has = cur.includes(oid)
      if (has) return { ...s, [g.id]: cur.filter((x) => x !== oid) }
      if (!g.is_multiple) return { ...s, [g.id]: [oid] }
      const max = maxFor(g)
      if (max !== null && cur.length >= max) return s
      return { ...s, [g.id]: [...cur, oid] }
    })
  }

  const groupsValid = groups.every((g) => countFor(g) >= minFor(g))
  const canAdd = !loading && groupsValid

  const confirm = () => {
    const modifiers = []
    groups.forEach((g) => {
      ;(sel[g.id] || []).forEach((oid) => {
        const opt = (g.options || []).find((o) => o.id === oid)
        modifiers.push({
          option_id: oid,
          quantity: 1,
          option_name: opt?.name,
          group_name: g.name,
        })
      })
    })
    onConfirm(modifiers)
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold">{product.name}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600" aria-label={t('common.close')}>✕</button>
        </div>

        {loading ? (
          <p className="py-8 text-center text-sm text-slate-400">{t('modifierModal.loading')}</p>
        ) : error ? (
          <ErrorBanner message={error} />
        ) : groups.length === 0 ? (
          <p className="py-8 text-center text-sm text-slate-400">{t('modifierModal.noOptions')}</p>
        ) : (
          <div className="space-y-4">
            {groups.map((g) => (
              <div key={g.id}>
                <div className="flex items-center justify-between mb-1.5">
                  <p className="text-sm font-semibold">
                    {g.name}
                    {g.is_required ? <span className="text-crimson-600"> *</span> : <span className="text-slate-400 text-xs"> ({t('common.optional')})</span>}
                  </p>
                  <span className="text-[11px] text-slate-400">
                    {t('modifierModal.selectedCount', { count: countFor(g), max: maxFor(g) ?? '∞' })}
                  </span>
                </div>
                <div className="flex flex-wrap gap-2">
                  {(g.options || []).map((o) => {
                    const active = (sel[g.id] || []).includes(o.id)
                    return (
                      <button
                        key={o.id}
                        type="button"
                        onClick={() => toggle(g, o.id)}
                        className={`rounded-lg border px-3 py-1.5 text-xs font-medium transition ${active ? 'border-navy bg-navy text-white' : 'border-slate-200 text-slate-600 hover:border-navy'}`}
                      >
                        {o.name}{Number(o.extra_price) > 0 ? ` +${fmt(Number(o.extra_price))}` : ''}
                      </button>
                    )
                  })}
                </div>
                {countFor(g) < minFor(g) && g.is_required && (
                  <p className="mt-1 text-[11px] text-crimson-600">{t('modifierModal.requiredSelect', { min: minFor(g) })}</p>
                )}
              </div>
            ))}
          </div>
        )}

        {!canAdd && !loading && !error && <p className="mt-4 text-sm text-crimson-600">{t('modifierModal.selectRequired')}</p>}
        <div className="flex justify-end gap-2 mt-5">
          <GhostBtn onClick={onClose}>{t('common.cancel')}</GhostBtn>
          <PrimaryBtn onClick={confirm} disabled={!canAdd}>{t('modifierModal.addToCart')}</PrimaryBtn>
        </div>
      </div>
    </div>
  )
}
