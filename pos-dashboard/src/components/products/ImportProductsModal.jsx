import { useRef, useState } from 'react'
import api from '../../api/client.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'
import { useBusiness } from '../../context/BusinessContext.jsx'

// Parse a CSV line, handling double-quoted fields (the common cases).
function parseCsvLine(line) {
  const out = []
  let cur = ''
  let inQuotes = false
  for (let i = 0; i < line.length; i++) {
    const ch = line[i]
    if (inQuotes) {
      if (ch === '"') {
        if (line[i + 1] === '"') { cur += '"'; i++ } else { inQuotes = false }
      } else {
        cur += ch
      }
    } else if (ch === '"') {
      inQuotes = true
    } else if (ch === ',') {
      out.push(cur); cur = ''
    } else {
      cur += ch
    }
  }
  out.push(cur)
  return out
}

const HEADER = 'name,sku,barcode,category,description,emoji,purchase_price,selling_price,stock_quantity,low_stock_threshold,expiry_date,is_active'

export default function ImportProductsModal({ open, onClose, onImported }) {
  const { t } = useLocale()
  const { businessType } = useBusiness()
  const [file, setFile] = useState(null)
  const [paste, setPaste] = useState('')
  const [busy, setBusy] = useState(false)
  const [result, setResult] = useState(null)
  const [error, setError] = useState('')
  const fileRef = useRef(null)

  if (!open) return null

  const reset = () => { setFile(null); setPaste(''); setResult(null); setError('') }

  const submit = async () => {
    setBusy(true); setError(''); setResult(null)
    try {
      let body
      if (file) {
        const fd = new FormData()
        fd.append('file', file)
        if (businessType) fd.append('business_type', businessType)
        body = fd
      } else if (paste.trim()) {
        const rows = paste.trim().split(/\r?\n/).map(parseCsvLine)
        body = { rows }
        if (businessType) body.business_type = businessType
      } else {
        setError(t('products.chooseFile'))
        setBusy(false)
        return
      }
      const r = await api.post('/products/import', body)
      setResult(r.data.data)
      onImported?.()
    } catch (e) {
      setError(e.response?.data?.message || e.message || t('products.importError'))
    } finally {
      setBusy(false)
    }
  }

  const close = () => { reset(); onClose() }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50" onClick={close} />
      <div className="relative w-full max-w-lg max-h-[90vh] overflow-y-auto rounded-2xl bg-white p-6 shadow-2xl">
        <div className="flex items-center justify-between mb-3">
          <h2 className="text-lg font-bold text-slate-900">{t('products.import')}</h2>
          <button onClick={close} className="text-slate-400 hover:text-slate-600">✕</button>
        </div>

        <p className="text-xs text-slate-500 mb-4">
          {t('products.importHint')}
        </p>

        <label className="block text-sm font-medium text-slate-700 mb-1">{t('products.importFile')}</label>
        <input
          ref={fileRef}
          type="file"
          accept=".csv,text/csv"
          onChange={(e) => { setFile(e.target.files?.[0] || null); setPaste('') }}
          className="w-full rounded-xl border border-slate-200 px-3 py-2 text-sm"
        />

        <div className="text-center text-xs text-slate-400 my-2">{t('products.or')}</div>

        <label className="block text-sm font-medium text-slate-700 mb-1">{t('products.importPaste')}</label>
        <textarea
          value={paste}
          onChange={(e) => { setPaste(e.target.value); setFile(null) }}
          rows="6"
          placeholder={HEADER}
          className="w-full rounded-xl border border-slate-200 px-3 py-2 text-xs font-mono text-slate-700 outline-none focus:ring-2 focus:ring-emerald-500"
        />

        {error && <div className="mt-3 rounded-xl bg-red-50 px-4 py-3 text-sm text-red-700">{error}</div>}

        {result && (
          <div className="mt-3 rounded-xl bg-emerald-50 px-4 py-3 text-sm">
            <p className="font-semibold text-emerald-800">
              {result.created} {t('products.created')} · {result.updated} {t('products.updated')} · {result.failed} {t('products.failed')}
            </p>
            {result.errors?.length > 0 && (
              <ul className="mt-2 space-y-1 max-h-40 overflow-y-auto">
                {result.errors.map((e, i) => (
                  <li key={i} className="text-xs text-red-600">{t('products.importLine').replace('{line}', e.line).replace('{message}', e.message)}</li>
                ))}
              </ul>
            )}
          </div>
        )}

        <div className="mt-5 flex justify-end gap-2">
          <button onClick={close} className="rounded-xl bg-slate-100 px-4 py-2.5 text-sm font-medium text-slate-700 hover:bg-slate-200">{t('common.close')}</button>
          <button onClick={submit} disabled={busy} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50">
            {busy ? '…' : t('products.import')}
          </button>
        </div>
      </div>
    </div>
  )
}
