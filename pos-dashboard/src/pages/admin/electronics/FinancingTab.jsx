import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { Card, EmptyState, GhostBtn, fmt } from '../../../components/ui.jsx'
import { useCurrency } from '../../../utils/currency.js'

const toList = (d) => (Array.isArray(d) ? d : (d?.rows || d?.items || []))

// Financing management: provider portfolio + installment plans with approval.
export default function FinancingTab() {
  useCurrency()
  const { t } = useLocale()
  const [providers, setProviders] = useState([])
  const [totals, setTotals] = useState({})
  const [plans, setPlans] = useState([])
  const [error, setError] = useState('')
  const [msg, setMsg] = useState('')

  const load = useCallback(async () => {
    try {
      const [p, pl] = await Promise.all([
        api.get('/electronics/finance/providers'),
        api.get('/electronics/installments'),
      ])
      setProviders(toList(p.data?.data?.providers))
      setTotals(p.data?.data?.totals || {})
      setPlans(toList(pl.data?.data))
    } catch (e) { setError(e.response?.data?.message || t('electronics.errLoadFinancing')) }
  }, [t])
  useEffect(() => { load() }, [load])

  const approve = async (plan) => {
    setError(''); setMsg('')
    try { const r = await api.post(`/electronics/installments/${plan.id}/approve`, {}); setMsg(r.data?.message || t('common.done')); load() }
    catch (e) { setError(e.response?.data?.message || t('electronics.errApproveFinancing')) }
  }

  return (
    <div className="space-y-4">
      {msg && <p className="text-sm text-emerald-600">{msg}</p>}
      {error && <p className="text-sm text-rose-600">{error}</p>}

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.financingProvidersTitle')}</h3>
        <div className="grid grid-cols-2 md:grid-cols-4 gap-3 mb-4">
          <div className="rounded-lg border border-slate-200 p-3"><p className="text-xs text-slate-500">{t('common.plan')}</p><p className="text-lg font-semibold text-navy">{totals.plans ?? 0}</p></div>
          <div className="rounded-lg border border-slate-200 p-3"><p className="text-xs text-slate-500">{t('common.financed')}</p><p className="text-lg font-semibold text-navy">{fmt(totals.financed_amount)}</p></div>
          <div className="rounded-lg border border-slate-200 p-3"><p className="text-xs text-slate-500">{t('common.paid')}</p><p className="text-lg font-semibold text-emerald-600">{fmt(totals.collected)}</p></div>
          <div className="rounded-lg border border-slate-200 p-3"><p className="text-xs text-slate-500">{t('electronics.outstanding')}</p><p className="text-lg font-semibold text-rose-600">{fmt(totals.outstanding)}</p></div>
        </div>
        {providers.length === 0 ? <EmptyState label={t('common.noData')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('electronics.provider')}</th><th className="px-3 py-2 font-medium text-end">{t('common.plan')}</th><th className="px-3 py-2 font-medium text-end">{t('common.financed')}</th><th className="px-3 py-2 font-medium text-end">{t('common.paid')}</th><th className="px-3 py-2 font-medium text-end">{t('electronics.outstanding')}</th><th className="px-3 py-2 font-medium text-end">{t('electronics.overdue')}</th></tr></thead>
              <tbody>
                {providers.map((p) => (
                  <tr key={p.provider} className="border-t border-slate-100">
                    <td className="px-3 py-2 text-slate-700">{p.provider}</td>
                    <td className="px-3 py-2 text-end">{p.plans}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.financed_amount)}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.collected)}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.outstanding)}</td>
                    <td className="px-3 py-2 text-end">{p.overdue_installments}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      <Card className="p-5">
        <h3 className="text-base font-semibold text-slate-800 mb-3">{t('electronics.financingPlansTitle')}</h3>
        {plans.length === 0 ? <EmptyState label={t('electronics.emptyPlans')} /> : (
          <div className="overflow-auto rounded-lg border border-slate-200">
            <table className="w-full text-sm">
              <thead className="bg-slate-50 text-slate-500 text-start"><tr><th className="px-3 py-2 font-medium">{t('common.plan')}</th><th className="px-3 py-2 font-medium">{t('common.customer')}</th><th className="px-3 py-2 font-medium">{t('electronics.provider')}</th><th className="px-3 py-2 font-medium text-end">{t('common.financed')}</th><th className="px-3 py-2 font-medium">{t('common.status')}</th><th className="px-3 py-2 font-medium text-end">{t('common.actions')}</th></tr></thead>
              <tbody>
                {plans.map((p) => (
                  <tr key={p.id} className="border-t border-slate-100">
                    <td className="px-3 py-2 font-mono text-slate-700">{p.plan_number}</td>
                    <td className="px-3 py-2 text-slate-500">{p.customer_name}</td>
                    <td className="px-3 py-2 text-slate-500">{p.finance_provider || t('common.inHouse')}</td>
                    <td className="px-3 py-2 text-end">{fmt(p.financed_amount)}</td>
                    <td className="px-3 py-2 text-slate-500">{t(`electronics.status.${p.status}`)}</td>
                    <td className="px-3 py-2 text-end">{!p.approved_at && <GhostBtn onClick={() => approve(p)} className="!py-1 !px-2 text-xs">{t('electronics.approve')}</GhostBtn>}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </div>
  )
}
