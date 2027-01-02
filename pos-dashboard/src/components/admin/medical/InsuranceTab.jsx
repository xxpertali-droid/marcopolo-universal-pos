import { useCallback, useEffect, useState } from 'react'
import api from '../../../api/client.js'
import { Card, EmptyState, inputCls, labelCls, PrimaryBtn, fmt, ErrorBanner, LoadingState } from '../../ui.jsx'
import { useLocale } from '../../../i18n/LocaleContext.jsx'
import { useCurrency } from '../../../utils/currency.js'

// Insurance billing (medical only): providers + claims.
// GET/POST/PUT/DELETE /pharmacy/insurance-providers and /pharmacy/insurance-claims.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))
const backendError = (err) =>
  err?.response?.data?.errors
    ? Object.values(err.response.data.errors).flat().join(' · ')
    : err?.response?.data?.message

export default function InsuranceTab() {
  useCurrency()
  const { t } = useLocale()
  const [sub, setSub] = useState('providers')
  const [providers, setProviders] = useState([])
  const [claims, setClaims] = useState([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [busy, setBusy] = useState(false)
  const [pForm, setPForm] = useState({ name: '', code: '', coverage_percent: '80' })
  const [cForm, setCForm] = useState({ insurance_provider_id: '', policy_number: '', member_name: '' })

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const [p, c] = await Promise.all([
        api.get('/pharmacy/insurance-providers'),
        api.get('/pharmacy/insurance-claims', { params: { per_page: 50 } }),
      ])
      setProviders(toList(p.data?.data))
      setClaims(toList(c.data?.data))
    } catch (e) { setError(backendError(e) || t('medical.errLoad')) } finally { setLoading(false) }
  }, [t])

  useEffect(() => { load() }, [load])

  const saveProvider = async (e) => {
    e.preventDefault()
    if (!pForm.name.trim()) { setError(t('medical.errPatient')); return }
    setBusy(true); setError('')
    try {
      await api.post('/pharmacy/insurance-providers', {
        name: pForm.name.trim(),
        code: pForm.code.trim() || null,
        coverage_percent: Number(pForm.coverage_percent) || 0,
      })
      setPForm({ name: '', code: '', coverage_percent: '80' })
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  const saveClaim = async (e) => {
    e.preventDefault()
    if (!cForm.insurance_provider_id) { setError(t('medical.errSave')); return }
    setBusy(true); setError('')
    try {
      await api.post('/pharmacy/insurance-claims', {
        insurance_provider_id: Number(cForm.insurance_provider_id),
        policy_number: cForm.policy_number.trim() || null,
        member_name: cForm.member_name.trim() || null,
      })
      setCForm({ insurance_provider_id: '', policy_number: '', member_name: '' })
      await load()
    } catch (err) { setError(backendError(err) || t('medical.errSave')) } finally { setBusy(false) }
  }

  return (
    <div className="space-y-4">
      <div className="flex gap-2">
        {['providers', 'claims'].map((s) => (
          <button key={s} onClick={() => setSub(s)}
            className={`rounded-xl px-3.5 py-2 text-sm font-semibold ${sub === s ? 'bg-sky-600 text-white' : 'bg-white text-slate-600 ring-1 ring-slate-200'}`}>
            {s === 'providers' ? t('pharmacy.providers') : t('pharmacy.claims')}
          </button>
        ))}
      </div>

      {error && <ErrorBanner message={error} />}

      {sub === 'providers' && (
        <>
          <Card className="p-4">
            <form onSubmit={saveProvider} className="grid gap-3 sm:grid-cols-3">
              <div>
                <label className={labelCls} htmlFor="ins-name">{t('pharmacy.name')}</label>
                <input id="ins-name" value={pForm.name} onChange={(e) => setPForm((f) => ({ ...f, name: e.target.value }))} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="ins-code">{t('common.code')}</label>
                <input id="ins-code" value={pForm.code} onChange={(e) => setPForm((f) => ({ ...f, code: e.target.value }))} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="ins-cov">{t('pharmacy.coverage')}</label>
                <input id="ins-cov" type="number" min="0" max="100" value={pForm.coverage_percent} onChange={(e) => setPForm((f) => ({ ...f, coverage_percent: e.target.value }))} className={inputCls} />
              </div>
              <div className="sm:col-span-3 flex justify-end">
                <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('pharmacy.newProvider')}</PrimaryBtn>
              </div>
            </form>
          </Card>
          {loading ? <Card><LoadingState /></Card> : providers.length === 0 ? <Card><EmptyState label={t('pharmacy.noData')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-100">
                  <thead>
                    <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3 text-start">{t('pharmacy.name')}</th>
                      <th className="px-5 py-3 text-start">{t('common.code')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.coverage')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {providers.map((p) => (
                      <tr key={p.id}>
                        <td className="px-5 py-3 text-sm font-semibold text-slate-800">{p.name}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{p.code || '—'}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{p.coverage_percent}%</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </>
      )}

      {sub === 'claims' && (
        <>
          <Card className="p-4">
            <form onSubmit={saveClaim} className="grid gap-3 sm:grid-cols-3">
              <div>
                <label className={labelCls} htmlFor="cl-provider">{t('pharmacy.provider')}</label>
                <select id="cl-provider" value={cForm.insurance_provider_id} onChange={(e) => setCForm((f) => ({ ...f, insurance_provider_id: e.target.value }))} className={inputCls}>
                  <option value="">—</option>
                  {providers.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}
                </select>
              </div>
              <div>
                <label className={labelCls} htmlFor="cl-policy">{t('pharmacy.policyNumber')}</label>
                <input id="cl-policy" value={cForm.policy_number} onChange={(e) => setCForm((f) => ({ ...f, policy_number: e.target.value }))} className={inputCls} />
              </div>
              <div>
                <label className={labelCls} htmlFor="cl-member">{t('pharmacy.memberName')}</label>
                <input id="cl-member" value={cForm.member_name} onChange={(e) => setCForm((f) => ({ ...f, member_name: e.target.value }))} className={inputCls} />
              </div>
              <div className="sm:col-span-3 flex justify-end">
                <PrimaryBtn type="submit" disabled={busy}>{busy ? t('common.saving') : t('pharmacy.newClaim')}</PrimaryBtn>
              </div>
            </form>
          </Card>
          {loading ? <Card><LoadingState /></Card> : claims.length === 0 ? <Card><EmptyState label={t('pharmacy.noData')} /></Card> : (
            <Card className="overflow-hidden">
              <div className="overflow-x-auto">
                <table className="min-w-full divide-y divide-slate-100">
                  <thead>
                    <tr className="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-500">
                      <th className="px-5 py-3 text-start">{t('pharmacy.claimAmount')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.patientCopay')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.status')}</th>
                      <th className="px-5 py-3 text-start">{t('pharmacy.provider')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-slate-100">
                    {claims.map((c) => (
                      <tr key={c.id}>
                        <td className="px-5 py-3 text-sm text-slate-800">{fmt(c.claim_amount)}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{fmt(c.patient_copay)}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{c.status}</td>
                        <td className="px-5 py-3 text-sm text-slate-600">{c.provider?.name || '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </Card>
          )}
        </>
      )}
    </div>
  )
}
