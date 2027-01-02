import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, GhostBtn, fmt, ErrorBanner, LoadingState } from '../../../components/ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Catering setup: venue management + package builder (per-head / flat package
// with a dish list). Both are scoped to the active business type by the API.
const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

const emptyVenue = { name: '', address: '', capacity: '', rental_cost: '', notes: '', is_active: true }
const emptyPackage = { name: '', description: '', pricing_mode: 'per_head', per_head_rate: '', package_price: '', min_guests: '', items: [], is_active: true }

export default function CateringSetupPage() {
  useCurrency()
  const { t } = useLocale()
  const [venues, setVenues] = useState([])
  const [packages, setPackages] = useState([])
  const [products, setProducts] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [venueForm, setVenueForm] = useState(null)
  const [pkgForm, setPkgForm] = useState(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [v, p] = await Promise.all([
        api.get('/catering-venues'),
        api.get('/catering-packages'),
      ])
      setVenues(toList(v.data?.data)); setPackages(toList(p.data?.data)); setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('catering.errLoad'))
    } finally { setLoading(false) }
  }, [t])

  const loadProducts = useCallback(async () => {
    try { setProducts(toList((await api.get('/products', { params: { per_page: 100 } })).data?.data)) } catch { /* non-critical */ }
  }, [])

  useEffect(() => { load(); loadProducts() }, [load, loadProducts])

  const saveVenue = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    const payload = {
      name: venueForm.name, address: venueForm.address || null,
      capacity: Number(venueForm.capacity) || 0, rental_cost: Number(venueForm.rental_cost) || 0,
      notes: venueForm.notes || null, is_active: !!venueForm.is_active,
    }
    try {
      if (venueForm.id) await api.put(`/catering-venues/${venueForm.id}`, payload)
      else await api.post('/catering-venues', payload)
      setVenueForm(null); await load()
    } catch (err) { setError(err.response?.data?.message || t('catering.errSave')) }
    finally { setBusy(false) }
  }

  const deleteVenue = async (row) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-venues/${row.id}`); await load() }
    catch (err) { setError(err.response?.data?.message || t('catering.errDelete')) }
    finally { setBusy(false) }
  }

  const savePackage = async (e) => {
    e.preventDefault(); setBusy(true); setError('')
    const payload = {
      name: pkgForm.name, description: pkgForm.description || null,
      pricing_mode: pkgForm.pricing_mode,
      per_head_rate: Number(pkgForm.per_head_rate) || 0,
      package_price: Number(pkgForm.package_price) || 0,
      min_guests: Number(pkgForm.min_guests) || 0,
      items: (pkgForm.items || []).filter((i) => i.product_id).map((i) => ({
        product_id: Number(i.product_id), quantity: Number(i.quantity) || 1,
        unit_price: i.unit_price === '' ? null : Number(i.unit_price),
      })),
      is_active: !!pkgForm.is_active,
    }
    try {
      if (pkgForm.id) await api.put(`/catering-packages/${pkgForm.id}`, payload)
      else await api.post('/catering-packages', payload)
      setPkgForm(null); await load()
    } catch (err) { setError(err.response?.data?.message || t('catering.errSave')) }
    finally { setBusy(false) }
  }

  const deletePackage = async (row) => {
    setBusy(true); setError('')
    try { await api.delete(`/catering-packages/${row.id}`); await load() }
    catch (err) { setError(err.response?.data?.message || t('catering.errDelete')) }
    finally { setBusy(false) }
  }

  const setItem = (i, k, v) => setPkgForm((f) => ({ ...f, items: f.items.map((row, idx) => idx === i ? { ...row, [k]: v } : row) }))
  const addItem = () => setPkgForm((f) => ({ ...f, items: [...f.items, { product_id: '', quantity: '1', unit_price: '' }] }))
  const removeItem = (i) => setPkgForm((f) => ({ ...f, items: f.items.filter((_, idx) => idx !== i) }))

  if (loading) return <Card><LoadingState /></Card>

  return (
    <div className="space-y-6">
      {error && <ErrorBanner message={error} />}

      {/* Venues */}
      <Card className="p-0 overflow-hidden">
        <div className="flex items-center justify-between px-5 py-4 border-b border-slate-100">
          <h2 className="font-bold text-slate-900">{t('catering.venuesTitle')}</h2>
          <PrimaryBtn onClick={() => setVenueForm({ ...emptyVenue })} className="!bg-white !text-orange-700 hover:!bg-white/90">+ {t('catering.venueAdd')}</PrimaryBtn>
        </div>
        {venues.length === 0 ? (
          <div className="p-6"><EmptyState label={t('catering.venuesEmpty')} /></div>
        ) : (
          <div className="overflow-x-auto">
          <table className="min-w-full divide-y divide-slate-100">
            <thead>
              <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th className="px-5 py-3 text-start">{t('catering.venueName')}</th>
                <th className="px-5 py-3 text-start">{t('catering.venueAddress')}</th>
                <th className="px-5 py-3 text-start">{t('catering.capacity')}</th>
                <th className="px-5 py-3 text-start">{t('catering.venueRental')}</th>
                <th className="px-5 py-3 text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {venues.map((v) => (
                <tr key={v.id}>
                  <td className="px-5 py-3 text-sm font-semibold text-slate-800">{v.name}</td>
                  <td className="px-5 py-3 text-sm text-slate-600">{v.address || '—'}</td>
                  <td className="px-5 py-3 text-sm text-slate-600">{v.capacity || '—'}</td>
                  <td className="px-5 py-3 text-sm text-slate-600">{fmt(v.rental_cost)}</td>
                  <td className="px-5 py-3 text-end whitespace-nowrap">
                    <button onClick={() => setVenueForm({ ...v })} className="text-xs font-semibold text-navy hover:underline me-3">{t('bulk.edit')}</button>
                    <button onClick={() => deleteVenue(v)} className="text-xs font-semibold text-crimson-600 hover:underline">{t('common.delete')}</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        )}
      </Card>

      {/* Packages */}
      <Card className="p-0 overflow-hidden">
        <div className="flex items-center justify-between px-5 py-4 border-b border-slate-100">
          <h2 className="font-bold text-slate-900">{t('catering.packagesTitle')}</h2>
          <PrimaryBtn onClick={() => setPkgForm({ ...emptyPackage, items: [] })} className="!bg-white !text-orange-700 hover:!bg-white/90">+ {t('catering.packageAdd')}</PrimaryBtn>
        </div>
        {packages.length === 0 ? (
          <div className="p-6"><EmptyState label={t('catering.packagesEmpty')} /></div>
        ) : (
          <div className="overflow-x-auto">
          <table className="min-w-full divide-y divide-slate-100">
            <thead>
              <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                <th className="px-5 py-3 text-start">{t('catering.packageName')}</th>
                <th className="px-5 py-3 text-start">{t('catering.pricingModel')}</th>
                <th className="px-5 py-3 text-start">{t('catering.packageMinGuests')}</th>
                <th className="px-5 py-3 text-start">{t('catering.menu')}</th>
                <th className="px-5 py-3 text-end">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {packages.map((p) => (
                <tr key={p.id}>
                  <td className="px-5 py-3">
                    <p className="text-sm font-semibold text-slate-800">{p.name}</p>
                    {p.description && <p className="text-xs text-slate-500">{p.description}</p>}
                  </td>
                  <td className="px-5 py-3 text-sm text-slate-600">
                    {p.pricing_mode === 'package'
                      ? `${t('catering.package')} — ${fmt(p.package_price)}`
                      : `${t('catering.perHead')} — ${fmt(p.per_head_rate)}`}
                  </td>
                  <td className="px-5 py-3 text-sm text-slate-600">{p.min_guests || '—'}</td>
                  <td className="px-5 py-3 text-sm text-slate-600">{(p.items || []).length}</td>
                  <td className="px-5 py-3 text-end whitespace-nowrap">
                    <button onClick={() => setPkgForm({ ...p, items: (p.items || []).map((i) => ({ product_id: i.product_id || '', quantity: i.quantity ?? 1, unit_price: i.unit_price ?? '' })) })} className="text-xs font-semibold text-navy hover:underline me-3">{t('bulk.edit')}</button>
                    <button onClick={() => deletePackage(p)} className="text-xs font-semibold text-crimson-600 hover:underline">{t('common.delete')}</button>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
          </div>
        )}
      </Card>

      {/* Venue modal */}
      {venueForm && (
        <form onSubmit={saveVenue} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setVenueForm(null)} />
          <div className="relative w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl space-y-3">
            <h2 className="text-lg font-bold">{venueForm.id ? t('catering.venueEdit') : t('catering.venueAdd')}</h2>
            <div><label className={labelCls}>{t('catering.venueName')}</label><input required value={venueForm.name} onChange={(e) => setVenueForm((f) => ({ ...f, name: e.target.value }))} className={inputCls} /></div>
            <div><label className={labelCls}>{t('catering.venueAddress')}</label><input value={venueForm.address} onChange={(e) => setVenueForm((f) => ({ ...f, address: e.target.value }))} className={inputCls} /></div>
            <div className="grid grid-cols-2 gap-3">
              <div><label className={labelCls}>{t('catering.capacity')}</label><input type="number" min="0" value={venueForm.capacity} onChange={(e) => setVenueForm((f) => ({ ...f, capacity: e.target.value }))} className={inputCls} /></div>
              <div><label className={labelCls}>{t('catering.venueRental')}</label><input type="number" min="0" step="any" value={venueForm.rental_cost} onChange={(e) => setVenueForm((f) => ({ ...f, rental_cost: e.target.value }))} className={inputCls} /></div>
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <GhostBtn type="button" onClick={() => setVenueForm(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}

      {/* Package modal */}
      {pkgForm && (
        <form onSubmit={savePackage} className="fixed inset-0 z-50 flex items-center justify-center p-4">
          <div className="absolute inset-0 bg-slate-900/50" onClick={() => setPkgForm(null)} />
          <div className="relative w-full max-w-lg rounded-2xl bg-white p-6 shadow-2xl max-h-[90vh] overflow-y-auto space-y-3">
            <h2 className="text-lg font-bold">{pkgForm.id ? t('catering.packageEdit') : t('catering.packageAdd')}</h2>
            <div><label className={labelCls}>{t('catering.packageName')}</label><input required value={pkgForm.name} onChange={(e) => setPkgForm((f) => ({ ...f, name: e.target.value }))} className={inputCls} /></div>
            <div><label className={labelCls}>{t('catering.packageDescription')}</label><input value={pkgForm.description} onChange={(e) => setPkgForm((f) => ({ ...f, description: e.target.value }))} className={inputCls} /></div>
            <div className="grid grid-cols-2 gap-3">
              <div>
                <label className={labelCls}>{t('catering.pricingModel')}</label>
                <select value={pkgForm.pricing_mode} onChange={(e) => setPkgForm((f) => ({ ...f, pricing_mode: e.target.value }))} className={inputCls}>
                  <option value="per_head">{t('catering.perHead')}</option>
                  <option value="package">{t('catering.package')}</option>
                </select>
              </div>
              <div><label className={labelCls}>{t('catering.packageMinGuests')}</label><input type="number" min="0" value={pkgForm.min_guests} onChange={(e) => setPkgForm((f) => ({ ...f, min_guests: e.target.value }))} className={inputCls} /></div>
            </div>
            {pkgForm.pricing_mode === 'per_head'
              ? <div><label className={labelCls}>{t('catering.perHeadRate')}</label><input type="number" min="0" step="any" value={pkgForm.per_head_rate} onChange={(e) => setPkgForm((f) => ({ ...f, per_head_rate: e.target.value }))} className={inputCls} /></div>
              : <div><label className={labelCls}>{t('catering.packagePrice')}</label><input type="number" min="0" step="any" value={pkgForm.package_price} onChange={(e) => setPkgForm((f) => ({ ...f, package_price: e.target.value }))} className={inputCls} /></div>}
            <div>
              <div className="flex items-center justify-between mb-1">
                <label className={labelCls}>{t('catering.menu')}</label>
                <button type="button" onClick={addItem} className="text-xs font-semibold text-navy hover:underline">+ {t('catering.addItem')}</button>
              </div>
              {(pkgForm.items || []).map((it, i) => (
                <div key={i} className="grid grid-cols-[1fr_76px_110px_auto] gap-2 mb-2 items-center">
                  <select value={it.product_id} onChange={(e) => setItem(i, 'product_id', e.target.value)} className={inputCls}>
                    <option value="">{t('catering.dishPlaceholder')}…</option>
                    {products.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                  </select>
                  <input type="number" min="1" value={it.quantity} onChange={(e) => setItem(i, 'quantity', e.target.value)} className={inputCls} />
                  <input type="number" min="0" step="any" value={it.unit_price} onChange={(e) => setItem(i, 'unit_price', e.target.value)} className={inputCls} placeholder={t('catering.price')} />
                  <button type="button" onClick={() => removeItem(i)} className="text-slate-400 hover:text-crimson-600">✕</button>
                </div>
              ))}
            </div>
            <div className="flex justify-end gap-2 pt-2">
              <GhostBtn type="button" onClick={() => setPkgForm(null)}>{t('common.cancel')}</GhostBtn>
              <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('common.save')}</PrimaryBtn>
            </div>
          </div>
        </form>
      )}
    </div>
  )
}
