import { useCallback, useEffect, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

const inp = 'w-full rounded-lg border border-slate-200 px-2.5 py-1.5 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'
const label = 'block text-[11px] font-medium text-slate-500 mb-0.5'

// Manages a product's variants (size/colour) with independent CRUD — each
// variant has its own price override, barcode/SKU and stock. Used from
// ProductForm when editing an existing product.
export default function ProductVariantsEditor({ productId }) {
  const { t } = useLocale()
  const [rows, setRows] = useState([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const [message, setMessage] = useState('')

  const load = useCallback(async () => {
    try {
      const r = await api.get(`/products/${productId}/variants`)
      setRows(r.data.data.map((v) => ({ ...v, size: v.size ?? '', color: v.color ?? '', price: v.price ?? '', purchase_price: v.purchase_price ?? '', _isNew: false })))
    } catch (e) {
      setError(e.response?.data?.message || t('variants.loadError'))
    }
  }, [productId, t])

  useEffect(() => { load() }, [load])

  const upd = (i, k, val) => setRows((rs) => rs.map((r, idx) => (idx === i ? { ...r, [k]: val } : r)))

  const add = () => {
    setRows((rs) => [...rs, { _isNew: true, name: '', size: '', color: '', sku: '', barcode: '', price: '', purchase_price: '', stock_quantity: 0, is_active: true }])
    setMessage('')
  }

  const remove = (i) => {
    const row = rows[i]
    if (row._isNew) { setRows((rs) => rs.filter((_, idx) => idx !== i)); return }
    if (!window.confirm(t('variants.confirmDelete').replace('{name}', row.name))) return
    api.delete(`/variants/${row.id}`).then(() => { setMessage(t('variants.deleted')); load() }).catch((e) => setError(e.response?.data?.message || t('variants.deleteError')))
  }

  const save = async () => {
    setBusy(true); setError(''); setMessage('')
    let created = 0, updated = 0
    try {
      for (const row of rows) {
        const payload = {
          name: row.name.trim(),
          size: row.size || null,
          color: row.color || null,
          sku: row.sku || null,
          barcode: row.barcode || null,
          price: row.price === '' ? null : Number(row.price),
          purchase_price: row.purchase_price === '' ? null : Number(row.purchase_price),
          stock_quantity: Number(row.stock_quantity || 0),
          is_active: !!row.is_active,
        }
        if (row._isNew) {
          await api.post(`/products/${productId}/variants`, payload)
          created++
        } else {
          await api.put(`/variants/${row.id}`, payload)
          updated++
        }
      }
      setMessage(t('variants.saved').replace('{created}', created).replace('{updated}', updated))
      await load()
    } catch (e) {
      setError(e.response?.data?.errors ? Object.values(e.response.data.errors).flat().join(' · ') : (e.response?.data?.message || t('variants.saveError')))
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="sm:col-span-2 rounded-xl ring-1 ring-slate-200 p-3 bg-slate-50/50">
      <div className="flex items-center justify-between mb-2">
        <p className="text-sm font-semibold text-slate-700">{t('variants.title')}</p>
        <button type="button" onClick={add} className="text-xs font-semibold text-emerald-700 hover:underline">{t('variants.add')}</button>
      </div>

      {rows.length === 0 && <p className="text-xs text-slate-400 mb-2">{t('variants.empty')}</p>}

      {rows.map((row, i) => (
        <div key={row._isNew ? `new-${i}` : row.id} className="grid grid-cols-2 sm:grid-cols-8 gap-2 mb-2 items-end">
          <div className="col-span-2 sm:col-span-2">
            <label className={label}>{t('variants.name')}</label>
            <input value={row.name} onChange={(e) => upd(i, 'name', e.target.value)} className={inp} placeholder={t('variants.namePlaceholder')} />
          </div>
          <div>
            <label className={label}>{t('garments.size')}</label>
            <input value={row.size || ''} onChange={(e) => upd(i, 'size', e.target.value)} className={inp} placeholder="M" />
          </div>
          <div>
            <label className={label}>{t('garments.colour')}</label>
            <input value={row.color || ''} onChange={(e) => upd(i, 'color', e.target.value)} className={inp} placeholder={t('garments.colour')} />
          </div>
          <div>
            <label className={label}>{t('variants.price')}</label>
            <input type="number" step="0.01" min="0" value={row.price} onChange={(e) => upd(i, 'price', e.target.value)} className={inp} placeholder="—" />
          </div>
          <div>
            <label className={label}>{t('common.stock')}</label>
            <input type="number" min="0" value={row.stock_quantity} onChange={(e) => upd(i, 'stock_quantity', e.target.value)} className={inp} />
          </div>
          <div>
            <label className={label}>{t('products.sku')}</label>
            <input value={row.sku || ''} onChange={(e) => upd(i, 'sku', e.target.value)} className={inp} placeholder={t('variants.optional')} />
          </div>
          <div>
            <label className={label}>{t('products.barcode')}</label>
            <input value={row.barcode || ''} onChange={(e) => upd(i, 'barcode', e.target.value)} className={inp} placeholder={t('variants.optional')} />
          </div>
          <div className="flex items-center gap-1">
            <button type="button" onClick={() => remove(i)} className="text-xs text-red-500 hover:text-red-700 hover:underline">{t('variants.remove')}</button>
            <label className="ms-1 flex items-center gap-1 text-[11px] text-slate-500">
              <input type="checkbox" checked={!!row.is_active} onChange={(e) => upd(i, 'is_active', e.target.checked)} className="h-3.5 w-3.5 rounded" /> {t('common.active')}
            </label>
          </div>
        </div>
      ))}

      <div className="flex items-center gap-3 mt-2">
        <button type="button" onClick={save} disabled={busy} className="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
          {busy ? t('variants.saving') : t('variants.save')}
        </button>
        {message && <span className="text-xs text-emerald-700">{message}</span>}
        {error && <span className="text-xs text-red-600">{error}</span>}
      </div>
    </div>
  )
}
