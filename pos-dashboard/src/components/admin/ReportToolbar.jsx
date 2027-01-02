import { Icon } from '../../icons.jsx'
import { exportCsv, exportExcel, exportPdf } from '../../utils/export.js'
import { useLocale } from '../../i18n/LocaleContext.jsx'

export default function ReportToolbar({ from, to, onFromChange, onToChange, onApply, rows = [], columns = [], name = 'report' }) {
  const { t } = useLocale()
  return (
    <div className="flex flex-wrap items-end gap-3 bg-white rounded-2xl p-4 ring-1 ring-slate-200/60">
      <div className="w-40">
        <label className="block text-sm font-medium text-slate-700 mb-1">{t('common.from')}</label>
        <input type="date" value={from} onChange={(e) => onFromChange(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15" />
      </div>
      <div className="w-40">
        <label className="block text-sm font-medium text-slate-700 mb-1">{t('common.to')}</label>
        <input type="date" value={to} onChange={(e) => onToChange(e.target.value)} className="w-full rounded-lg border border-slate-200 px-3 py-2 text-sm outline-none focus:border-navy focus:ring-2 focus:ring-navy/15" />
      </div>
      <button onClick={onApply} className="rounded-xl bg-navy px-4 py-2.5 text-sm font-semibold text-white hover:bg-navy-700">{t('common.apply')}</button>
      <div className="flex-1" />
      <button onClick={() => exportCsv(rows, columns, name)} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
        <Icon name="download" className="h-4 w-4" /> {t('common.csv')}
      </button>
      <button onClick={() => exportExcel(rows, columns, name)} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
        <Icon name="download" className="h-4 w-4" /> {t('common.excel')}
      </button>
      <button onClick={() => exportPdf({ rows, columns, filename: name, title: name, subtitle: [from, to].filter(Boolean).join(' → ') })} className="inline-flex items-center gap-1.5 rounded-xl bg-white px-3 py-2.5 text-sm font-medium text-slate-600 ring-1 ring-slate-200 hover:bg-slate-50">
        <Icon name="print" className="h-4 w-4" /> {t('common.pdf')}
      </button>
    </div>
  )
}
