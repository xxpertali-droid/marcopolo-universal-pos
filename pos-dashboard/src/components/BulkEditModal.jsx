// BulkEditModal
//
// The reusable "bulk edit" dialog. The parent selects which fields are
// editable for the module and supplies the current row values for preview.
//
// Props:
//   open          boolean
//   onClose       () => void
//   onApply       (payload) => void    payload = { fields, strategy, preview }
//   busy          boolean
//   fields        array of { key, label, type: 'number'|'text'|'select'|'boolean',
//                             options?: [{value,label}], numeric?: boolean }
//   rows          array of current records (for the preview table)
//   preview       array|null          server-side preview rows (id + changes)
//   onPreview     (fields, strategy) => void   triggers a server preview
//   t             translate function (optional; uses useLocale when omitted)
//
// The modal is used by any table page that supports bulk edit.

import { useMemo, useState } from 'react'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { PrimaryBtn, GhostBtn } from './ui.jsx'

export function BulkEditModal({
  open,
  onClose,
  onApply,
  busy = false,
  fields = [],
  rows = [],
  preview = null,
  onPreview,
}) {
  const { t } = useLocale()
  const [selected, setSelected] = useState(() => new Set())
  const [values, setValues] = useState({})
  const [strategy, setStrategy] = useState('replace')

  // Reset when the modal opens.
  const [lastOpen, setLastOpen] = useState(open)
  if (open !== lastOpen) {
    setLastOpen(open)
    if (open) {
      setSelected(new Set())
      setValues({})
      setStrategy('replace')
    }
  }

  const toggleField = (key) => {
    setSelected((prev) => {
      const next = new Set(prev)
      if (next.has(key)) next.delete(key)
      else next.add(key)
      return next
    })
  }

  const setValue = (key, v) => setValues((prev) => ({ ...prev, [key]: v }))

  const selectedFields = useMemo(
    () => fields.filter((f) => selected.has(f.key)),
    [fields, selected]
  )

  const canPreview = selectedFields.length > 0 && selectedFields.every((f) => String(values[f.key] ?? '').trim() !== '')
  const canApply = canPreview && !busy

  const buildPayload = (withPreview) => {
    const payload = {}
    for (const f of selectedFields) {
      let v = values[f.key]
      if (f.type === 'number') v = Number(v)
      else if (f.type === 'boolean') v = v === true || v === 'true'
      payload[f.key] = v
    }
    return { fields: payload, strategy, preview: withPreview }
  }

  if (!open) return null

  const renderPreviewRows = () => {
    if (preview && Array.isArray(preview) && preview.length) {
      return (
        <div className="overflow-x-auto">
        <table className="w-full text-start text-xs mt-3">
          <thead>
            <tr className="text-slate-400 border-b border-slate-100">
              <th className="py-1.5 font-medium">{t('bulk.field')}</th>
              <th className="py-1.5 font-medium">{t('common.product')}</th>
              <th className="py-1.5 font-medium text-end">{t('bulk.current')}</th>
              <th className="py-1.5 font-medium text-end">{t('bulk.new')}</th>
            </tr>
          </thead>
          <tbody className="divide-y divide-slate-50">
            {preview.slice(0, 8).map((r) =>
              Object.entries(r.changes || {}).map(([k, v]) => {
                const f = fields.find((x) => x.key === k)
                return (
                  <tr key={`${r.id}-${k}`}>
                    <td className="py-1 text-slate-500">{f?.label || k}</td>
                    <td className="py-1 text-slate-700">{r.name}</td>
                    <td className="py-1 text-end text-slate-400">{formatCurrent(r, k)}</td>
                    <td className="py-1 text-end font-semibold text-slate-900">{formatValue(v)}</td>
                  </tr>
                )
              })
            )}
          </tbody>
        </table>
        </div>
      )
    }
    if (rows.length) {
      return (
        <p className="mt-3 text-xs text-slate-400">
          {t('bulk.progress').replace('{done}', 0).replace('{total}', rows.length)}
        </p>
      )
    }
    return null
  }

  const formatCurrent = (row, key) => {
    const f = fields.find((x) => x.key === key)
    if (f?.type === 'boolean') return row[key] ? '✓' : '—'
    return row[key] ?? '—'
  }
  const formatValue = (v) => {
    if (typeof v === 'boolean') return v ? '✓' : '—'
    if (typeof v === 'number' && !Number.isInteger(v)) return Number(v).toFixed(2)
    return String(v ?? '—')
  }

  return (
    <div className="fixed inset-0 z-50 flex items-center justify-center p-4">
      <div className="absolute inset-0 bg-slate-900/50 backdrop-blur-sm" onClick={onClose} aria-hidden="true" />
      <div className="relative w-full max-w-2xl rounded-2xl bg-white shadow-2xl ring-1 ring-slate-200/80" role="dialog" aria-modal="true">
        <div className="flex items-center justify-between border-b border-slate-100 px-6 py-4">
          <h3 className="text-lg font-bold text-slate-900">{t('bulk.edit')}</h3>
          <button onClick={onClose} className="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700" aria-label={t('common.close')}>
            <svg className="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" strokeWidth={2}>
              <path strokeLinecap="round" strokeLinejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
          </button>
        </div>

        <div className="max-h-[70vh] overflow-y-auto px-6 py-5">
          <p className="text-sm text-slate-500 mb-3">
            {t('bulk.selected').replace('{count}', rows.length)} — {t('bulk.noFields')}
          </p>

          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3">
            {fields.map((f) => {
              const checked = selected.has(f.key)
              return (
                <div key={f.key} className={`rounded-xl border p-3 transition ${checked ? 'border-navy bg-navy-50/60' : 'border-slate-200'}`}>
                  <label className="flex items-center gap-2 text-sm font-medium text-slate-700">
                    <input
                      type="checkbox"
                      checked={checked}
                      onChange={() => toggleField(f.key)}
                      className="h-4 w-4 rounded border-slate-300 text-navy focus:ring-navy/30"
                    />
                    {f.label}
                  </label>
                  {checked && (
                    <div className="mt-2">
                      {f.type === 'select' ? (
                        <select
                          value={values[f.key] ?? ''}
                          onChange={(e) => setValue(f.key, e.target.value)}
                          className="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm"
                        >
                          <option value="">—</option>
                          {(f.options || []).map((o) => (
                            <option key={o.value} value={o.value}>{o.label}</option>
                          ))}
                        </select>
                      ) : f.type === 'boolean' ? (
                        <select
                          value={values[f.key] === undefined ? '' : String(values[f.key])}
                          onChange={(e) => setValue(f.key, e.target.value === 'true')}
                          className="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm"
                        >
                          <option value="">—</option>
                          <option value="true">✓</option>
                          <option value="false">✕</option>
                        </select>
                      ) : (
                        <input
                          type="number"
                          step={f.type === 'number' ? '0.01' : '1'}
                          value={values[f.key] ?? ''}
                          onChange={(e) => setValue(f.key, e.target.value)}
                          placeholder={f.placeholder || ''}
                          className="w-full rounded-lg border border-slate-200 px-2 py-1.5 text-sm"
                        />
                      )}
                      {f.numeric && (
                        <select
                          value={strategy}
                          onChange={(e) => setStrategy(e.target.value)}
                          className="mt-2 w-full rounded-lg border border-slate-200 px-2 py-1.5 text-xs text-slate-500"
                        >
                          <option value="replace">{t('bulk.replace')}</option>
                          <option value="increase">{t('bulk.increase')}</option>
                          <option value="decrease">{t('bulk.decrease')}</option>
                          <option value="percent_increase">{t('bulk.percentIncrease')}</option>
                          <option value="percent_decrease">{t('bulk.percentDecrease')}</option>
                        </select>
                      )}
                    </div>
                  )}
                </div>
              )
            })}
          </div>

          {selectedFields.length > 0 && rows.length > 0 && renderPreviewRows()}
        </div>

        <div className="flex justify-end gap-2 border-t border-slate-100 px-6 py-4">
          <GhostBtn onClick={onClose} disabled={busy}>{t('common.cancel')}</GhostBtn>
          {onPreview && (
            <GhostBtn onClick={() => onPreview(buildPayload(true))} disabled={!canPreview || busy}>
              {t('bulk.preview')}
            </GhostBtn>
          )}
          <PrimaryBtn onClick={() => onApply(buildPayload(false))} disabled={!canApply}>
            {busy ? t('bulk.processing') : t('bulk.apply')}
          </PrimaryBtn>
        </div>
      </div>
    </div>
  )
}

export default BulkEditModal
