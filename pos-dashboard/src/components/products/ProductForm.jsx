import { useEffect, useRef, useState } from 'react'
import api from '../../api/client.js'
import ProductVariantsEditor from './ProductVariantsEditor.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { ErrorBanner } from '../ui.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'
import { productAttributesForBusinessType, normalizeBusinessType, businessTypeLabel } from '../../utils/business.js'

const inp = 'w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:ring-2 focus:ring-emerald-500 focus:border-transparent'
const label = 'block text-sm font-medium text-slate-700 mb-1'

// Enumerated option labels for the per-vertical product attributes. Values
// mirror the backend StoreProductRequest validation exactly.
const FOOD_TYPE_OPTIONS = [
  ['fresh_produce', 'Fresh produce'], ['fruit', 'Fruit'], ['vegetable', 'Vegetable'],
  ['meat', 'Meat'], ['seafood', 'Seafood'], ['dairy', 'Dairy'], ['bakery', 'Bakery'],
  ['dry_goods', 'Dry goods'], ['beverage', 'Beverage'], ['household', 'Household'], ['other', 'Other'],
]
const STORAGE_TYPE_OPTIONS = [['ambient', 'Ambient'], ['chilled', 'Chilled'], ['frozen', 'Frozen']]
const PRODUCTION_STAGE_OPTIONS = [
  ['mixing', 'Mixing'], ['baking', 'Baking'], ['cooling', 'Cooling'], ['finishing', 'Finishing'],
]

const empty = {
  name: '', category_id: '', brand_id: '', unit_id: '', sku: '', barcode: '', emoji: '',
  description: '', purchase_price: '', selling_price: '', stock_quantity: 0,
  low_stock_threshold: 5, expiry_date: '', is_active: true,
  // Business-specific attributes (only the active vertical's are shown).
  wholesale_price: '', min_order_qty: 0, is_weighable: false, weight_value: '',
  perishable: false, generic_name: '', dosage_strength: '', discount_percent: '', loyalty_points: 0,
  billing_type: '', service_duration_minutes: '',
  // Grocery catalog metadata + bakery production metadata.
  plu: '', food_type: '', storage_type: '', shelf_life_days: '', batch_tracking: false,
  is_seasonal: false, season_name: '', is_packaging: false, is_semi_finished: false, production_stage: '',
  // Additional selling units (strip/box/dozen…) — `unit_id`, `conversion_factor`
  // (base units per pack), optional `price`, `is_default`. The base unit is
  // `unit_id` above. Mirrors the backend `product_units` payload.
  product_units: [],
}

export default function ProductForm({ open, product, categories, onClose, onSaved }) {
  const { t } = useLocale()
  const { businessType, settings } = useBusiness()
  // Translated option labels, falling back to the canonical English.
  const optLabel = (v, fallback) => { const key = `productForm.opt.${v}`; const val = t(key); return val === key ? fallback : val }
  const [form, setForm] = useState(empty)
  const [image, setImage] = useState(null)
  const [removeImage, setRemoveImage] = useState(false)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')
  const fileRef = useRef()
  const editing = !!product

  // Brand/unit options for the form, loaded from the API.
  const [brands, setBrands] = useState([])
  const [units, setUnits] = useState([])
  const [newBrand, setNewBrand] = useState(null)
  const [newUnit, setNewUnit] = useState(null)

  const loadLookups = () => {
    api.get('/brands').then((r) => setBrands(r.data.data)).catch(() => {})
    api.get('/units').then((r) => setUnits(r.data.data)).catch(() => {})
  }

  useEffect(() => {
    if (!open) return
    loadLookups()
    if (product) {
      setForm({
        name: product.name, category_id: product.category_id, brand_id: product.brand_id || '',
        unit_id: product.unit_id || '', sku: product.sku || '',
        barcode: product.barcode || '', emoji: product.emoji || '', description: product.description || '',
        purchase_price: product.purchase_price, selling_price: product.selling_price,
        stock_quantity: product.stock_quantity, low_stock_threshold: product.low_stock_threshold,
        expiry_date: product.expiry_date || '', is_active: !!product.is_active,
        wholesale_price: product.wholesale_price ?? '', min_order_qty: product.min_order_qty ?? 0,
        is_weighable: !!product.is_weighable, weight_value: product.weight_value ?? '',
        perishable: !!product.perishable, generic_name: product.generic_name || '',
        dosage_strength: product.dosage_strength || '', discount_percent: product.discount_percent ?? '',
        loyalty_points: product.loyalty_points ?? 0,
        billing_type: product.billing_type || '',
        service_duration_minutes: product.service_duration_minutes ?? '',
        plu: product.plu || '', food_type: product.food_type || '',
        storage_type: product.storage_type || '',
        shelf_life_days: product.shelf_life_days ?? '',
        batch_tracking: !!product.batch_tracking,
        is_seasonal: !!product.is_seasonal, season_name: product.season_name || '',
        is_packaging: !!product.is_packaging, is_semi_finished: !!product.is_semi_finished,
        production_stage: product.production_stage || '',
        product_units: (product.productUnits || []).map((u) => ({
          unit_id: u.unit_id ?? '',
          conversion_factor: u.conversion_factor ?? 1,
          price: u.price ?? '',
          is_default: !!u.is_default,
        })),
      })
    } else setForm(empty)
    setImage(null)
    setRemoveImage(false)
    setError('')
  }, [open, product])

  if (!open) return null

  // Business-specific attributes for the active vertical (empty = base form only).
  const attrs = productAttributesForBusinessType(businessType)

  // Units the backend recommends for this business type but that are not yet in
  // the global list — surfaced as one-tap quick-add chips.
  const suggestedUnits = (settings?.default_units?.[normalizeBusinessType(businessType)] || [])
    .map((u) => ({ name: u[0], symbol: u[1] || '' }))
    .filter((u) => !units.some((x) => x.name === u.name))

  // Live preview for a newly-selected file, the product's current image, or a
  // placeholder when the image is being removed.
  const preview = image
    ? URL.createObjectURL(image)
    : removeImage
      ? null
      : (editing ? product?.image_url : null)

  const set = (k) => (e) => setForm((f) => ({ ...f, [k]: e.target.type === 'checkbox' ? e.target.checked : e.target.value }))

  // --- Additional selling units (strip / box / dozen / carton) ---
  const setUnit = (i, k, val) => setForm((f) => ({
    ...f,
    product_units: f.product_units.map((u, idx) => (idx === i ? { ...u, [k]: val } : u)),
  }))
  const addUnit = () => setForm((f) => ({
    ...f,
    product_units: [...f.product_units, { unit_id: '', conversion_factor: 1, price: '', is_default: f.product_units.length === 0 }],
  }))
  const removeUnit = (i) => setForm((f) => {
    const units = f.product_units.filter((_, idx) => idx !== i)
    // If the removed row was the default, promote the first remaining row.
    if (units.length > 0 && !units.some((u) => u.is_default)) units[0].is_default = true
    return { ...f, product_units: units }
  })

  // One-tap add of a unit recommended for the active business type, then select it.
  const addUnitByName = async (name, symbol) => {
    try {
      const r = await api.post('/units', { name, symbol })
      await loadLookups()
      setForm((f) => ({ ...f, unit_id: r.data.data.id }))
    } catch (err) {
      setError(err.response?.data?.message || t('productForm.addError'))
    }
  }

  const quickAdd = async (kind) => {
    const name = kind === 'brand' ? newBrand : newUnit
    if (!name.trim()) return
    try {
      const r = kind === 'brand'
        ? await api.post('/brands', { name: name.trim() })
        : await api.post('/units', { name: name.trim() })
      await loadLookups()
      setForm((f) => ({ ...f, [kind === 'brand' ? 'brand_id' : 'unit_id']: r.data.data.id }))
      if (kind === 'brand') setNewBrand(null); else setNewUnit(null)
    } catch (err) {
      setError(err.response?.data?.message || t('productForm.addError'))
    }
  }

  const submit = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      // Build the payload explicitly — NEVER spread `...form` here. The form
      // state carries every business-specific attribute key (so fields hidden
      // for the active vertical keep their value in state), and spreading it
      // would send irrelevant fields (e.g. `min_order_qty: 0` or
      // `is_weighable: false`) to a vertical that does not support them, which
      // the backend then rejects with a per-vertical validation error. Base
      // fields are always included; business attributes are added only when
      // the active vertical surfaces them (mirrors StoreProductRequest).
      const payload = {
        name: form.name,
        category_id: Number(form.category_id),
        brand_id: form.brand_id ? Number(form.brand_id) : null,
        unit_id: form.unit_id ? Number(form.unit_id) : null,
        sku: form.sku || null,
        barcode: form.barcode || null,
        emoji: form.emoji || null,
        description: form.description || null,
        purchase_price: Number(form.purchase_price || 0),
        selling_price: Number(form.selling_price || 0),
        stock_quantity: Number(form.stock_quantity || 0),
        low_stock_threshold: Number(form.low_stock_threshold || 0),
        is_active: form.is_active,
        // Business-specific attributes: only those relevant to the active
        // vertical are sent (empty values are omitted so legacy records are
        // never overwritten with blanks). The backend enforces the same
        // whitelist, so an irrelevant field can never reach the wrong vertical.
        ...(attrs.includes('expiry_date') ? { expiry_date: form.expiry_date || null } : {}),
        ...(attrs.includes('wholesale_price') && form.wholesale_price !== '' ? { wholesale_price: Number(form.wholesale_price) } : {}),
        ...(attrs.includes('min_order_qty') ? { min_order_qty: Number(form.min_order_qty || 0) } : {}),
        ...(attrs.includes('is_weighable') ? { is_weighable: !!form.is_weighable } : {}),
        ...(attrs.includes('weight_value') && form.weight_value !== '' ? { weight_value: Number(form.weight_value) } : {}),
        ...(attrs.includes('perishable') ? { perishable: !!form.perishable } : {}),
        ...(attrs.includes('generic_name') && form.generic_name ? { generic_name: form.generic_name } : {}),
        ...(attrs.includes('dosage_strength') && form.dosage_strength ? { dosage_strength: form.dosage_strength } : {}),
        ...(attrs.includes('discount_percent') && form.discount_percent !== '' ? { discount_percent: Number(form.discount_percent) } : {}),
        ...(attrs.includes('loyalty_points') ? { loyalty_points: Number(form.loyalty_points || 0) } : {}),
        ...(attrs.includes('billing_type') && form.billing_type ? { billing_type: form.billing_type } : {}),
        ...(attrs.includes('service_duration_minutes') && form.service_duration_minutes !== '' ? { service_duration_minutes: Number(form.service_duration_minutes) } : {}),
        // Grocery catalog metadata.
        ...(attrs.includes('plu') && form.plu ? { plu: form.plu } : {}),
        ...(attrs.includes('food_type') && form.food_type ? { food_type: form.food_type } : {}),
        ...(attrs.includes('storage_type') && form.storage_type ? { storage_type: form.storage_type } : {}),
        ...(attrs.includes('shelf_life_days') && form.shelf_life_days !== '' ? { shelf_life_days: Number(form.shelf_life_days) } : {}),
        ...(attrs.includes('batch_tracking') ? { batch_tracking: !!form.batch_tracking } : {}),
        // Bakery production metadata.
        ...(attrs.includes('is_seasonal') ? { is_seasonal: !!form.is_seasonal } : {}),
        ...(attrs.includes('season_name') && form.season_name ? { season_name: form.season_name } : {}),
        ...(attrs.includes('is_packaging') ? { is_packaging: !!form.is_packaging } : {}),
        ...(attrs.includes('is_semi_finished') ? { is_semi_finished: !!form.is_semi_finished } : {}),
        ...(attrs.includes('production_stage') && form.production_stage ? { production_stage: form.production_stage } : {}),
        // Tag new products with the active business type so the backend can
        // isolate them. Kept out of the update payload only when not editing a
        // business-tagged product (never re-tags silently).
        ...(businessType && !editing ? { business_type: businessType } : {}),
        ...(editing && product?.business_type ? { business_type: product.business_type } : {}),
        // Additional selling units. Only sent when the user actually configured
        // any — an untouched/new product must not trip the per-vertical rules.
        ...(form.product_units.length > 0
          ? { product_units: form.product_units.map((u) => ({
              unit_id: Number(u.unit_id),
              conversion_factor: Number(u.conversion_factor) || 1,
              price: u.price === '' ? null : Number(u.price),
              is_default: !!u.is_default,
            })) }
          : {}),
      }
      let saved
      if (editing) saved = (await api.put(`/products/${product.id}`, payload)).data.data
      else saved = (await api.post('/products', payload)).data.data

      if (image) {
        const fd = new FormData()
        fd.append('image', image)
        await api.post(`/products/${saved.id}/image`, fd)
      } else if (editing && removeImage) {
        await api.delete(`/products/${saved.id}/image`)
      }
      onSaved()
    } catch (err) {
      setError(
        err.response?.data?.errors
          ? Object.values(err.response.data.errors).flat().join(' · ')
          : err.response?.data?.message || t('productForm.saveError')
      )
    } finally {
      setBusy(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <form onSubmit={submit} className="relative bg-white rounded-2xl w-full max-w-lg p-6 shadow-2xl max-h-[92vh] overflow-y-auto">
        <div className="flex items-center justify-between mb-4">
          <h2 className="text-lg font-bold text-slate-900">{editing ? t('productForm.edit') : t('productForm.add')}</h2>
          <button type="button" onClick={onClose} className="text-slate-400 hover:text-slate-600">✕</button>
        </div>

        {error && <ErrorBanner message={error} className="mb-4" />}

        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div className="sm:col-span-2">
            <label className={label}>{t('common.name')}</label>
            <input required value={form.name} onChange={set('name')} className={inp} placeholder={t('productForm.namePlaceholder')} />
          </div>
          <div>
            <label className={label}>{t('common.category')}</label>
            <select required value={form.category_id} onChange={set('category_id')} className={inp}>
              <option value="">{t('productForm.select')}</option>
              {categories.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
            </select>
          </div>
          <div>
            <label className={label}>{t('productForm.brand')}</label>
            <select value={form.brand_id} onChange={set('brand_id')} className={inp}>
              <option value="">{t('productForm.noBrand')}</option>
              {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
            </select>
            {newBrand !== null ? (
              <div className="flex gap-1 mt-1">
                <input autoFocus value={newBrand} onChange={(e) => setNewBrand(e.target.value)} placeholder={t('productForm.newBrandPlaceholder')} className={`${inp} text-xs`} />
                <button type="button" onClick={() => quickAdd('brand')} className="shrink-0 rounded-lg bg-emerald-600 px-2 text-xs font-semibold text-white">{t('common.add')}</button>
              </div>
            ) : (
              <button type="button" onClick={() => setNewBrand('')} className="text-[11px] text-emerald-700 hover:underline">{t('productForm.newBrand')}</button>
            )}
          </div>
          <div>
            <label className={label}>{t('productForm.unit')}</label>
            <select value={form.unit_id} onChange={set('unit_id')} className={inp}>
              <option value="">{t('productForm.noUnit')}</option>
              {units.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
            </select>
            {newUnit !== null ? (
              <div className="flex gap-1 mt-1">
                <input autoFocus value={newUnit} onChange={(e) => setNewUnit(e.target.value)} placeholder={t('productForm.newUnitPlaceholder')} className={`${inp} text-xs`} />
                <button type="button" onClick={() => quickAdd('unit')} className="shrink-0 rounded-lg bg-emerald-600 px-2 text-xs font-semibold text-white">{t('common.add')}</button>
              </div>
            ) : (
              <button type="button" onClick={() => setNewUnit('')} className="text-[11px] text-emerald-700 hover:underline">{t('productForm.newUnit')}</button>
            )}
          </div>
          {suggestedUnits.length > 0 && (
            <div className="sm:col-span-2">
              <p className="text-[11px] text-slate-400 mb-1.5">{t('productForm.suggestedUnits', { type: businessTypeLabel(businessType, t) })}</p>
              <div className="flex flex-wrap gap-1.5">
                {suggestedUnits.map((u) => (
                  <button
                    key={u.name}
                    type="button"
                    onClick={() => addUnitByName(u.name, u.symbol)}
                    className="rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-medium text-emerald-700 ring-1 ring-emerald-200 hover:bg-emerald-100"
                  >
                    + {u.name}
                  </button>
                ))}
              </div>
            </div>
          )}

          {/* Additional selling units (strip/box/dozen/carton). The unit picked
              above is the BASE; these rows let a cashier sell in packs. */}
          <div className="sm:col-span-2 rounded-xl ring-1 ring-slate-200 p-3 bg-slate-50/50">
            <div className="flex items-center justify-between mb-1">
              <p className="text-sm font-semibold text-slate-700">{t('productForm.sellingUnits')}</p>
              <button type="button" onClick={addUnit} className="text-xs font-semibold text-emerald-700 hover:underline">{t('productForm.addUnit')}</button>
            </div>
            <p className="text-[11px] text-slate-400 mb-2">{t('productForm.sellingUnitsHint')}</p>
            {form.product_units.length === 0 && <p className="text-xs text-slate-400 mb-1">{t('productForm.noUnits')}</p>}
            {form.product_units.map((u, i) => (
              <div key={i} className="grid grid-cols-2 sm:grid-cols-6 gap-2 mb-2 items-end">
                <div className="col-span-2 sm:col-span-2">
                  <label className={label}>{t('productForm.unit')}</label>
                  <select value={u.unit_id} onChange={(e) => setUnit(i, 'unit_id', e.target.value)} className={inp}>
                    <option value="">{t('productForm.select')}</option>
                    {units.map((x) => <option key={x.id} value={x.id}>{x.name}{x.symbol ? ` (${x.symbol})` : ''}</option>)}
                  </select>
                </div>
                <div>
                  <label className={label}>{t('productForm.unitConversion')}</label>
                  <input type="number" min="0.001" step="any" value={u.conversion_factor} onChange={(e) => setUnit(i, 'conversion_factor', e.target.value)} className={inp} placeholder="10" />
                </div>
                <div>
                  <label className={label}>{t('productForm.unitPrice')}</label>
                  <input type="number" min="0" step="0.01" value={u.price} onChange={(e) => setUnit(i, 'price', e.target.value)} className={inp} placeholder={t('productForm.optional')} />
                </div>
                <div className="flex items-center gap-3 pb-1">
                  <label className="flex items-center gap-1 text-[11px] text-slate-500">
                    <input type="checkbox" checked={!!u.is_default} onChange={(e) => setUnit(i, 'is_default', e.target.checked)} className="h-3.5 w-3.5 rounded" />
                    {t('productForm.defaultUnit')}
                  </label>
                </div>
                <div className="pb-1">
                  <button type="button" onClick={() => removeUnit(i)} className="text-xs text-red-500 hover:text-red-700 hover:underline">{t('productForm.removeUnit')}</button>
                </div>
              </div>
            ))}
          </div>

          <div>
            <label className={label}>{t('productForm.emoji')}</label>
            <input value={form.emoji} onChange={set('emoji')} className={inp} placeholder="☕" maxLength={4} />
          </div>
          <div>
            <label className={label}>{t('productForm.skuLabel')}</label>
            <input value={form.sku} onChange={set('sku')} className={inp} placeholder={t('productForm.skuPlaceholder')} />
          </div>
          <div>
            <label className={label}>{t('products.barcode')}</label>
            <input value={form.barcode} onChange={set('barcode')} className={inp} placeholder={t('productForm.optional')} />
          </div>
          <div>
            <label className={label}>{t('productForm.purchasePrice')}</label>
            <input required type="number" step="0.01" min="0" value={form.purchase_price} onChange={set('purchase_price')} className={inp} placeholder="0.00" />
          </div>
          <div>
            <label className={label}>{t('productForm.sellingPrice')}</label>
            <input required type="number" step="0.01" min="0" value={form.selling_price} onChange={set('selling_price')} className={inp} placeholder="0.00" />
          </div>
          <div>
            <label className={label}>{t('productForm.stockQuantity')}</label>
            <input required type="number" min="0" value={form.stock_quantity} onChange={set('stock_quantity')} className={inp} />
          </div>
          <div>
            <label className={label}>{t('productForm.lowStockThreshold')}</label>
            <input required type="number" min="0" value={form.low_stock_threshold} onChange={set('low_stock_threshold')} className={inp} />
          </div>
          {attrs.includes('expiry_date') && (
            <div>
              <label className={label}>{t('productForm.expiryDate')}</label>
              <input type="date" value={form.expiry_date || ''} onChange={set('expiry_date')} className={inp} />
              <p className="text-[10px] text-slate-400 mt-0.5">{t('productForm.expiryHint')}</p>
            </div>
          )}

          {/* Business-specific attributes — only for the active vertical. */}
          {attrs.includes('wholesale_price') && (
            <div>
              <label className={label}>{t('productForm.attr.wholesale_price')}</label>
              <input type="number" step="0.01" min="0" value={form.wholesale_price} onChange={set('wholesale_price')} className={inp} placeholder="0.00" />
            </div>
          )}
          {attrs.includes('min_order_qty') && (
            <div>
              <label className={label}>{t('productForm.attr.min_order_qty')}</label>
              <input type="number" min="0" value={form.min_order_qty} onChange={set('min_order_qty')} className={inp} />
            </div>
          )}
          {attrs.includes('generic_name') && (
            <div>
              <label className={label}>{t('productForm.attr.generic_name')}</label>
              <input value={form.generic_name} onChange={set('generic_name')} className={inp} placeholder={t('productForm.optional')} />
            </div>
          )}
          {attrs.includes('dosage_strength') && (
            <div>
              <label className={label}>{t('productForm.attr.dosage_strength')}</label>
              <input value={form.dosage_strength} onChange={set('dosage_strength')} className={inp} placeholder="e.g. 500mg" />
            </div>
          )}
          {attrs.includes('discount_percent') && (
            <div>
              <label className={label}>{t('productForm.attr.discount_percent')}</label>
              <input type="number" step="0.01" min="0" max="100" value={form.discount_percent} onChange={set('discount_percent')} className={inp} placeholder="0" />
            </div>
          )}
          {attrs.includes('loyalty_points') && (
            <div>
              <label className={label}>{t('productForm.attr.loyalty_points')}</label>
              <input type="number" min="0" value={form.loyalty_points} onChange={set('loyalty_points')} className={inp} />
            </div>
          )}
          {attrs.includes('billing_type') && (
            <div>
              <label className={label}>{t('productForm.attr.billing_type')}</label>
              <select value={form.billing_type} onChange={set('billing_type')} className={inp}>
                <option value="">—</option>
                <option value="fixed">{t('productForm.billingFixed')}</option>
                <option value="hourly">{t('productForm.billingHourly')}</option>
                <option value="recurring">{t('productForm.billingRecurring')}</option>
              </select>
            </div>
          )}
          {attrs.includes('service_duration_minutes') && form.billing_type && form.billing_type !== 'fixed' && (
            <div>
              <label className={label}>{t('productForm.attr.service_duration_minutes')}</label>
              <input type="number" min="0" value={form.service_duration_minutes} onChange={set('service_duration_minutes')} className={inp} placeholder="60" />
            </div>
          )}
          {attrs.includes('is_weighable') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.is_weighable} onChange={set('is_weighable')} className="h-4 w-4 rounded" />
              {t('productForm.attr.is_weighable')}
            </label>
          )}
          {attrs.includes('is_weighable') && form.is_weighable && (
            <div>
              <label className={label}>{t('productForm.attr.weight_value')}</label>
              <input type="number" step="0.001" min="0" value={form.weight_value} onChange={set('weight_value')} className={inp} placeholder="0.000" />
            </div>
          )}
          {attrs.includes('perishable') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.perishable} onChange={set('perishable')} className="h-4 w-4 rounded" />
              {t('productForm.attr.perishable')}
            </label>
          )}

          {/* Grocery catalog metadata — only for the active vertical. */}
          {attrs.includes('plu') && (
            <div>
              <label className={label}>{t('productForm.attr.plu')}</label>
              <input value={form.plu} onChange={set('plu')} className={inp} placeholder={t('productForm.optional')} />
            </div>
          )}
          {attrs.includes('food_type') && (
            <div>
              <label className={label}>{t('productForm.attr.food_type')}</label>
              <select value={form.food_type} onChange={set('food_type')} className={inp}>
                <option value="">—</option>
                {FOOD_TYPE_OPTIONS.map(([v, l]) => <option key={v} value={v}>{optLabel(v, l)}</option>)}
              </select>
            </div>
          )}
          {attrs.includes('storage_type') && (
            <div>
              <label className={label}>{t('productForm.attr.storage_type')}</label>
              <select value={form.storage_type} onChange={set('storage_type')} className={inp}>
                <option value="">—</option>
                {STORAGE_TYPE_OPTIONS.map(([v, l]) => <option key={v} value={v}>{optLabel(v, l)}</option>)}
              </select>
            </div>
          )}
          {attrs.includes('shelf_life_days') && (
            <div>
              <label className={label}>{t('productForm.attr.shelf_life_days')}</label>
              <input type="number" min="0" max="3650" value={form.shelf_life_days} onChange={set('shelf_life_days')} className={inp} placeholder="0" />
            </div>
          )}
          {attrs.includes('batch_tracking') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.batch_tracking} onChange={set('batch_tracking')} className="h-4 w-4 rounded" />
              {t('productForm.attr.batch_tracking')}
            </label>
          )}

          {/* Bakery production metadata — only for the active vertical. */}
          {attrs.includes('is_seasonal') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.is_seasonal} onChange={set('is_seasonal')} className="h-4 w-4 rounded" />
              {t('productForm.attr.is_seasonal')}
            </label>
          )}
          {attrs.includes('season_name') && form.is_seasonal && (
            <div>
              <label className={label}>{t('productForm.attr.season_name')}</label>
              <input value={form.season_name} onChange={set('season_name')} className={inp} placeholder={t('productForm.optional')} />
            </div>
          )}
          {attrs.includes('is_packaging') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.is_packaging} onChange={set('is_packaging')} className="h-4 w-4 rounded" />
              {t('productForm.attr.is_packaging')}
            </label>
          )}
          {attrs.includes('is_semi_finished') && (
            <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
              <input type="checkbox" checked={form.is_semi_finished} onChange={set('is_semi_finished')} className="h-4 w-4 rounded" />
              {t('productForm.attr.is_semi_finished')}
            </label>
          )}
          {attrs.includes('production_stage') && (
            <div>
              <label className={label}>{t('productForm.attr.production_stage')}</label>
              <select value={form.production_stage} onChange={set('production_stage')} className={inp}>
                <option value="">—</option>
                {PRODUCTION_STAGE_OPTIONS.map(([v, l]) => <option key={v} value={v}>{optLabel(v, l)}</option>)}
              </select>
            </div>
          )}

          {editing && product?.id && (
            <ProductVariantsEditor productId={product.id} />
          )}
          <div className="sm:col-span-2">
            <label className={label}>{t('products.description')}</label>
            <textarea rows={2} value={form.description} onChange={set('description')} className={inp} placeholder={t('productForm.optional')} />
          </div>
          <div className="sm:col-span-2">
            <label className={label}>{t('productForm.productImage')}</label>
            <div className="flex items-start gap-3">
              <div className="h-20 w-20 shrink-0 overflow-hidden rounded-xl bg-slate-100 ring-1 ring-slate-200 flex items-center justify-center text-2xl">
                {preview ? (
                  <img src={preview} alt={t('productForm.preview')} className="h-full w-full object-cover" />
                ) : (
                  <span>{form.emoji || '📦'}</span>
                )}
              </div>
              <div className="flex-1">
                <input ref={fileRef} type="file" accept="image/jpeg,image/png,image/webp,image/gif" onChange={(e) => { setImage(e.target.files?.[0] || null); setRemoveImage(false) }} className={inp} />
                <p className="text-xs text-slate-500 mt-1">
                  {image
                    ? t('productForm.selected').replace('{name}', image.name)
                    : removeImage
                      ? t('productForm.imageRemoved')
                      : editing && product?.image_url
                        ? t('productForm.imageCurrent')
                        : t('productForm.imageHint')}
                </p>
                <div className="mt-1 flex gap-2">
                  {image && (
                    <button type="button" onClick={() => setImage(null)} className="text-xs text-red-600 hover:underline">{t('productForm.removeSelection')}</button>
                  )}
                  {editing && product?.image_url && !removeImage && (
                    <button type="button" onClick={() => { setImage(null); setRemoveImage(true) }} className="text-xs text-red-600 hover:underline">{t('productForm.removeCurrentImage')}</button>
                  )}
                  {removeImage && (
                    <button type="button" onClick={() => setRemoveImage(false)} className="text-xs text-navy hover:underline">{t('productForm.keepImage')}</button>
                  )}
                </div>
              </div>
            </div>
          </div>
          <label className="sm:col-span-2 flex items-center gap-2 text-sm text-slate-700">
            <input type="checkbox" checked={form.is_active} onChange={set('is_active')} className="h-4 w-4 rounded" />
            {t('productForm.activeLabel')}
          </label>
        </div>

        <div className="flex justify-end gap-2 mt-6">
          <button type="button" onClick={onClose} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('common.cancel')}</button>
          <button type="submit" disabled={busy} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60">
            {busy ? t('productForm.saving') : editing ? t('productForm.saveChanges') : t('productForm.create')}
          </button>
        </div>
      </form>
    </div>
  )
}
