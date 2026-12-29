import { useEffect, useMemo, useState } from 'react'
import api from '../../api/client.js'
import { Icon } from '../../icons.jsx'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { fmt } from '../ui.jsx'

/**
 * Weight-entry modal for weighable grocery products.
 *
 * Supports manual weight entry (kg / g / L / ml), an optional fixed price
 * (price-embedded scale barcodes), and reading a configured scale through the
 * backend contract. The backend never fakes hardware: an unavailable scale
 * returns a 422 and the modal shows the error, leaving manual entry available.
 */
export default function WeightModal({ product, initial, onClose, onConfirm }) {
  const { t } = useLocale()
  const baseUnit = (product?.unit?.symbol || 'kg').toLowerCase()
  const isVolume = baseUnit === 'l' || baseUnit === 'ml'
  const units = isVolume ? ['L', 'ml'] : ['kg', 'g']

  const [weight, setWeight] = useState(String(initial?.weight ?? ''))
  const [unit, setUnit] = useState(initial?.weight_unit || (baseUnit === 'ml' ? 'ml' : baseUnit === 'l' ? 'L' : 'kg'))
  const [fixedPrice, setFixedPrice] = useState(initial?.price ? String(initial.price) : '')
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState('')

  useEffect(() => {
    setWeight(String(initial?.weight ?? ''))
    setUnit(initial?.weight_unit || (baseUnit === 'ml' ? 'ml' : baseUnit === 'l' ? 'L' : 'kg'))
    setFixedPrice(initial?.price ? String(initial.price) : '')
    setError('')
  }, [initial, baseUnit])

  // Convert the entered weight to the product's base unit (kg or L) so the
  // POS can price it per base unit and validate stock.
  const baseQty = useMemo(() => {
    const n = Number(weight)
    if (!Number.isFinite(n) || n <= 0) return 0
    const u = unit.toLowerCase()
    if (u === 'g' || u === 'ml') return Math.round((n / 1000) * 1000) / 1000
    return Math.round(n * 1000) / 1000
  }, [weight, unit])

  const unitPrice = Number(product?.selling_price) || 0
  const total = fixedPrice !== '' && Number(fixedPrice) > 0
    ? Number(fixedPrice)
    : Math.round(unitPrice * baseQty * 100) / 100

  const readScale = async () => {
    setBusy(true); setError('')
    try {
      // Ask the configured scale driver for a reading. The backend refuses
      // (422) when no hardware is connected — it never fakes a weight.
      const r = await api.post('/grocery/scales/read', {})
      const kg = Number(r.data?.data?.weight_kg)
      if (kg > 0) {
        setUnit('kg')
        setWeight(String(kg))
      }
    } catch (e) {
      setError(e.response?.data?.message || t('grocery.weight.scaleUnavailable'))
    } finally { setBusy(false) }
  }

  const confirm = () => {
    if (!(baseQty > 0)) { setError(t('grocery.weight.enterWeight')); return }
    onConfirm({
      weight: Number(weight),
      weight_unit: unit,
      baseQty,
      fixed_price: fixedPrice !== '' && Number(fixedPrice) > 0 ? Number(fixedPrice) : undefined,
    })
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={onClose} />
      <div className="relative w-full max-w-sm rounded-2xl bg-white p-6 shadow-2xl">
        <div className="mb-3 flex items-center justify-between">
          <h2 className="text-lg font-bold">{t('grocery.weight.title')}</h2>
          <button onClick={onClose} className="text-slate-400 hover:text-slate-600"><Icon name="x" className="h-5 w-5" /></button>
        </div>
        <p className="mb-4 text-sm text-slate-600">
          <span className="font-semibold">{product?.name}</span>
          <span className="ml-2 text-xs text-slate-400">{fmt(unitPrice)} / {baseUnit}</span>
        </p>

        <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">
          {t('grocery.weight.weight')}
        </label>
        <div className="mb-3 flex gap-2">
          <input
            type="number"
            min="0"
            step="0.001"
            autoFocus
            value={weight}
            onChange={(e) => setWeight(e.target.value)}
            className="flex-1 rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-crimson/60 focus:ring-3 focus:ring-crimson/10"
            placeholder="0.000"
          />
          <select
            value={unit}
            onChange={(e) => setUnit(e.target.value)}
            className="w-24 rounded-xl border border-slate-200 px-2 py-2.5 text-sm outline-none focus:border-crimson/60"
          >
            {units.map((u) => <option key={u} value={u}>{u}</option>)}
          </select>
        </div>

        <label className="mb-1 block text-xs font-semibold uppercase tracking-wide text-slate-400">
          {t('grocery.weight.fixedPrice')}
        </label>
        <input
          type="number"
          min="0"
          step="0.01"
          value={fixedPrice}
          onChange={(e) => setFixedPrice(e.target.value)}
          className="mb-3 w-full rounded-xl border border-slate-200 px-3 py-2.5 text-sm outline-none focus:border-crimson/60 focus:ring-3 focus:ring-crimson/10"
          placeholder={t('grocery.weight.fixedPriceOptional')}
        />

        <div className="mb-3 flex items-center justify-between rounded-xl bg-slate-50 px-3 py-2 text-sm">
          <span className="text-slate-500">{t('grocery.weight.total')}</span>
          <span className="font-bold text-navy">{fmt(total)}</span>
        </div>

        {error && <p className="mb-3 text-sm text-rose-600">{error}</p>}

        <div className="flex gap-2">
          <button
            type="button"
            onClick={readScale}
            disabled={busy}
            className="flex-1 rounded-xl border border-slate-200 py-2.5 text-sm font-semibold text-slate-600 hover:bg-slate-50 disabled:opacity-50"
          >
            {busy ? '…' : t('grocery.weight.readScale')}
          </button>
          <button
            type="button"
            onClick={confirm}
            className="flex-1 rounded-xl bg-crimson py-2.5 text-sm font-bold text-white hover:bg-crimson-600"
          >
            {t('grocery.weight.add')}
          </button>
        </div>
      </div>
    </div>
  )
}
