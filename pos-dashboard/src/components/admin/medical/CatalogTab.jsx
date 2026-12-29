import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'

// Pharmacy reference catalog manager (medical only):
//   - Generic medicines
//   - Active ingredients / salts
//   - Dosage forms
//   - Drug–drug interaction reference data
// Interaction data is reference information surfaced as a warning — it is never
// an autonomous clinical decision and never blocks a sale by itself.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

const SEVERITIES = ['minor', 'moderate', 'major', 'contraindicated']

export default function CatalogTab() {
  const { t } = useLocale()
  const [sub, setSub] = useState('generics')
  const [rows, setRows] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [form, setForm] = useState({ name: '', description: '' })
  const [ixForm, setIxForm] = useState({ ingredient_a: '', ingredient_b: '', severity: 'moderate', description: '', management: '', source: '' })

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const url = {
        generics: '/pharmacy/generics',
        ingredients: '/pharmacy/ingredients',
        dosageForms: '/pharmacy/dosage-forms',
        interactions: '/pharmacy/interactions',
      }[sub]
      const r = await api.get(url)
      setRows(toList(r.data?.data))
    } catch (e) {
      setError(backendError(e) || t('medical.errLoad'))
      setRows([])
    } finally { setLoading(false) }
  }, [sub, t])

  useEffect(() => { load() }, [load])
  useEffect(() => { setForm({ name: '', description: '' }); setError('') }, [sub])

  const setF = (k, v) => setForm((f) => ({ ...f, [k]: v }))
  const setIx = (k, v) => setIxForm((f) => ({ ...f, [k]: v }))

  const save = async (e) => {
    e.preventDefault()
    if (sub === 'interactions') {
      if (!ixForm.ingredient_a.trim() || !ixForm.ingredient_b.trim()) { setError(t('medical.errMedicine')); return }
      setBusy(true); setError('')
      try {
        await api.post('/pharmacy/interactions', {
          ingredient_a: ixForm.ingredient_a.trim(),
          ingredient_b: ixForm.ingredient_b.trim(),
          severity: ixForm.severity,
          description: ixForm.description.trim() || null,
          management: ixForm.management.trim() || null,
          source: ixForm.source.trim() || null,
        })
        setIxForm({ ingredient_a: '', ingredient_b: '', severity: 'moderate', description: '', management: '', source: '' })
        await load()
      } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
      return
    }
    if (!form.name.trim()) { setError(t('medical.errMedicine')); return }
    setBusy(true); setError('')
    try {
      const url = {
        generics: '/pharmacy/generics',
        ingredients: '/pharmacy/ingredients',
        dosageForms: '/pharmacy/dosage-forms',
      }[sub]
      await api.post(url, { name: form.name.trim(), description: form.description.trim() || null })
      setForm({ name: '', description: '' })
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  const destroy = async (row) => {
    setBusy(true); setError('')
    try {
      const url = {
        generics: '/pharmacy/generics',
        ingredients: '/pharmacy/ingredients',
        dosageForms: '/pharmacy/dosage-forms',
        interactions: '/pharmacy/interactions',
      }[sub]
      await api.delete(`${url}/${row.id}`)
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errDelete')) } finally { setBusy(false) }
  }

  const subTabs = [
    { id: 'generics', label: t('pharmacy.generics') },
    { id: 'ingredients', label: t('pharmacy.ingredients') },
    { id: 'dosageForms', label: t('pharmacy.dosageForms') },
    { id: 'interactions', label: t('pharmacy.interactions') },
  ]

  return (
    <div className="space-y-4">
      <div className="flex gap-2 flex-wrap">
        {subTabs.map((s) => (
          <button
            key={s.id}
            onClick={() => setSub(s.id)}
            className={`rounded-xl px-3.5 py-2 text-sm font-semibold transition ${
              sub === s.id ? 'bg-sky-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50'
            }`}
          >
            {s.label}
          </button>
        ))}
      </div>

      {error && <ErrorBanner message={error} />}

      <Card className="p-4">
        <form onSubmit={save} className="grid gap-3 sm:grid-cols-2">
          {sub === 'interactions' ? (
            <>
              <div>
                <label className={labelCls} htmlFor="ix-a">{t('pharmacy.ingredientA')}</label>
                <input id="ix-a" value={ixForm.ingredient_a} onChange={(e) => setIx('ingredient_a', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="ix-b">{t('pharmacy.ingredientB')}</label>
                <input id="ix-b" value={ixForm.ingredient_b} onChange={(e) => setIx('ingredient_b', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="ix-sev">{t('pharmacy.severity')}</label>
                <select id="ix-sev" value={ixForm.severity} onChange={(e) => setIx('severity', e.target.value)} className={inputCls}>
                  {SEVERITIES.map((s) => <option key={s} value={s}>{s}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls} htmlFor="ix-src">{t('pharmacy.source')}</label>
                <input id="ix-src" value={ixForm.source} onChange={(e) => setIx('source', e.target.value)} className={inputCls} />
              </div>
              <div className="sm:col-span-2">
                <label className={labelCls} htmlFor="ix-desc">{t('pharmacy.description')}</label>
                <input id="ix-desc" value={ixForm.description} onChange={(e) => setIx('description', e.target.value)} className={inputCls} />
              </div>
            </>
          ) : (
            <>
              <div>
                <label className={labelCls} htmlFor="cat-name">{t('pharmacy.name')}</label>
                <input id="cat-name" value={form.name} onChange={(e) => setF('name', e.target.value)} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="cat-desc">{t('pharmacy.description')}</label>
                <input id="cat-desc" value={form.description} onChange={(e) => setF('description', e.target.value)} className={inputCls} />
              </div>
            </>
          )}
          <div className="sm:col-span-2 flex justify-end">
            <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('pharmacy.add')}</PrimaryBtn>
          </div>
        </form>
      </Card>

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('pharmacy.noData')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  {sub === 'interactions' ? (
                    <>
                      <th className="px-5 py-3 text-start">{t('pharmacy.ingredientA')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.ingredientB')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.severity')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.source')}</th>
                    </>
                  ) : (
                    <>
                      <th className="px-5 py-3 text-start">{t('pharmacy.name')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.description')}</th>
                    </>
                  )}
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    {sub === 'interactions' ? (
                      <>
                        <td className="px-5 py-3 text-sm text-slate-700">{row.ingredient_a}</td>
                        <td className="px-5 py-3 text-sm text-slate-700">{row.ingredient_b}</td>
                        <td className="px-5 py-3 text-sm">
                          <span className={`rounded-full px-2 py-0.5 text-[10px] font-bold uppercase ${
                            row.severity === 'major' || row.severity === 'contraindicated'
                              ? 'bg-rose-100 text-rose-700'
                              : row.severity === 'moderate' ? 'bg-amber-100 text-amber-700' : 'bg-slate-100 text-slate-600'
                          }`}>{row.severity}</span>
                        </td>
                        <td className="px-5 py-3 text-sm text-slate-600">{row.source || '—'}</td>
                      </>
                    ) : (
                      <>
                        <td className="px-5 py-3 text-sm font-semibold text-slate-800">{row.name}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{row.description || '—'}</td>
                      </>
                    )}
                    <td className="px-5 py-3 text-end">
                      <button
                        onClick={() => destroy(row)}
                        disabled={busy}
                        className="rounded-lg bg-white px-2 py-1 text-[11px] font-semibold text-rose-600 ring-1 ring-slate-200 hover:bg-rose-50"
                      >
                        {t('pharmacy.delete')}
                      </button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}
    </div>
  )
}
