import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, PrimaryBtn, GhostBtn, fmt, inputCls, labelCls, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Icon } from '../../../icons.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Catering menu templates (module: bulk_menus) — reusable menus that drop into
// any event in one click. A template is a named set of menu lines (dish +
// quantity + optional unit price). Full CRUD against /catering-menu-templates.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const emptyForm = { name: '', items: [] }
const emptyItem = { product_id: '', quantity: '1', unit_price: '' }

export default function MenuTemplatesPage() {
  useCurrency()
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [editing, setEditing] = useState(null) // 'new' | template | null
  const [form, setForm] = useState(emptyForm)
  const [confirmDelete, setConfirmDelete] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [tpl, prod] = await Promise.all([
        api.get('/catering-menu-templates'),
        api.get('/products', { params: { per_page: 200 } }),
      ])
      setRows(toList(tpl.data?.data))
      setProducts(toList(prod.data?.data))
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('catering.errLoad'))
    } finally { setLoading(false) }
  }, [t])
  useEffect(() => { load() }, [load])

  const openNew = () => { setEditing('new'); setForm(emptyForm); setError('') }
  const openEdit = (row) => {
    setEditing(row)
    setForm({
      name: row.name || '',
      items: (row.items || []).map((i) => ({
        product_id: i.product_id || '', quantity: i.quantity ?? '1', unit_price: i.unit_price ?? '',
      })),
    })
    setError('')
  }

  const setItem = (idx, k, v) => setForm((f) => ({
    ...f, items: f.items.map((row, i) => (i === idx ? { ...row, [k]: v } : row)),
  }))
  const addItem = () => setForm((f) => ({ ...f, items: [...f.items, { ...emptyItem }] }))
  const removeItem = (idx) => setForm((f) => ({ ...f, items: f.items.filter((_, i) => i !== idx) }))

  const save = async (e) => {
    e.preventDefault()
    if (!form.name.trim()) { setError(t('catering.tplNameRequired')); return }
    const items = form.items
      .filter((i) => i.product_id)
      .map((i) => ({
        product_id: Number(i.product_id),
        quantity: Number(i.quantity) || 1,
        unit_price: i.unit_price === '' ? null : Number(i.unit_price),
      }))
    if (items.length === 0) { setError(t('catering.tplItemsRequired')); return }
    setBusy(true); setError('')
    try {
      const payload = { name: form.name.trim(), items }
      if (editing === 'new') await api.post('/catering-menu-templates', payload)
      else await api.put(`/catering-menu-templates/${editing.id}`, payload)
      setEditing(null); await load()
    } catch (err) {
      setError(err.response?.data?.message || t('catering.errSave'))
    } finally { setBusy(false) }
  }

  const destroy = async (id) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-menu-templates/${id}`); setConfirmDelete(null); await load() }
    catch (e) { setError(e.response?.data?.message || t('catering.errDelete')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between gap-3">
        <h2 className="text-base font-bold text-slate-900">{t('catering.tplTitle')}</h2>
        <PrimaryBtn onClick={openNew}>+ {t('catering.tplNew')}</PrimaryBtn>
      </div>

      {error && <ErrorBanner message={error} />}

      {loading ? (
        <Card><LoadingState /></Card>
      ) : rows.length === 0 ? (
        <Card><EmptyState label={t('catering.tplEmpty')} /></Card>
      ) : (
        <Card className="overflow-hidden">
          <div className="overflow-x-auto">
            <table className="min-w-full divide-y divide-slate-100">
              <thead>
                <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                  <th className="px-5 py-3 text-start">{t('common.name')}</th>
                  <th className="px-5 py-3 text-start">{t('catering.menu')}</th>
                  <th className="px-5 py-3 text-end">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-slate-100">
                {rows.map((row) => (
                  <tr key={row.id} className="hover:bg-slate-50/60">
                    <td className="px-5 py-3 text-sm font-semibold text-slate-800">{row.name}</td>
                    <td className="px-5 py-3 text-sm text-slate-600">
                      {(row.items || []).map((i, idx) => (
                        <span key={idx} className="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-xs me-1 mb-1">
                          {products.find((p) => String(p.id) === String(i.product_id))?.name || `#${i.product_id}`} × {i.quantity ?? 1}
                        </span>
                      ))}
                    </td>
                    <td className="px-5 py-3 text-end whitespace-nowrap">
                      <button onClick={() => openEdit(row)} className="rounded-lg bg-white p-1.5 text-slate-500 ring-1 ring-slate-200 hover:text-navy me-2" aria-label={t('common.edit')}><Icon name="edit" className="h-4 w-4" /></button>
                      {confirmDelete === row.id ? (
                        <>
                          <button onClick={() => destroy(row.id)} disabled={busy} className="rounded-lg bg-crimson-600 px-2 py-1.5 text-xs font-semibold text-white me-1">{t('common.confirm')}</button>
                          <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-white px-2 py-1.5 text-xs text-slate-500 ring-1 ring-slate-200">{t('common.cancel')}</button>
                        </>
                      ) : (
                        <button onClick={() => setConfirmDelete(row.id)} className="rounded-lg bg-white p-1.5 text-slate-400 ring-1 ring-slate-200 hover:text-crimson-600" aria-label={t('common.delete')}><Icon name="trash" className="h-4 w-4" /></button>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        </Card>
      )}

      {editing && (
        <form onSubmit={save} className="fixed inset-0 z-50 flex items-start justify-center p-4 overflow-y-auto">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setEditing(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl mt-10">
            <div className="flex items-center justify-between mb-4">
              <h2 className="text-lg font-bold">{editing === 'new' ? t('catering.tplNew') : t('catering.tplEdit')}</h2>
              <button type="button" onClick={() => setEditing(null)} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
            </div>
            <label className={labelCls} htmlFor="tpl-name">{t('common.name')}</label>
            <input id="tpl-name" value={form.name} onChange={(e) => setForm((f) => ({ ...f, name: e.target.value }))} className={`${inputCls} mb-3`} required />

            <div className="flex items-center justify-between mb-1">
              <label className={labelCls}>{t('catering.menu')}</label>
              <button type="button" onClick={addItem} className="text-xs font-semibold text-navy hover:underline">+ {t('catering.addItem')}</button>
            </div>
            {form.items.length === 0 && <p className="text-xs text-slate-400 mb-1">{t('catering.noMenu')}</p>}
            {form.items.map((m, i) => (
              <div key={i} className="grid grid-cols-[1fr_76px_110px_auto] gap-2 mb-2 items-center">
                <select value={m.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={inputCls}>
                  <option value="">{t('catering.dishPlaceholder')}…</option>
                  {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
                <input type="number" min="1" value={m.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={inputCls} placeholder={t('catering.qty')} />
                <input type="number" min="0" step="any" value={m.unit_price} onChange={(e) => setItem(i, 'unit_price', e.target.value)} className={inputCls} placeholder={t('catering.price')} />
                <button type="button" onClick={() => removeItem(i)} className="text-slate-400 hover:text-crimson-600"><Icon name="x" className="h-4 w-4" /></button>
              </div>
            ))}
            {error && <ErrorBanner message={error} className="mt-3" />}
            <div className="flex justify-end gap-2 mt-5">
              <GhostBtn type="button" onClick={() => setEditing(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
