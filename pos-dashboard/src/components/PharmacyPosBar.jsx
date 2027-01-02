import { useCallback, useEffect, useMemo, useState } from 'react'
import api from '../api/client.js'
import { inputCls, labelCls, fmt } from './ui.jsx'
import { useLocale } from '../i18n/LocaleContext.jsx'

// Pharmacy POS bar (module: prescriptions). Sits above the cart on the till:
//   - pick an existing prescription (verified ones list first)
//   - capture the patient + prescriber identity (required for controlled drugs)
//   - pick the authorising pharmacist (when the business requires one)
//   - run the server-side dispense check for the current cart and surface
//     blocking errors, drug-interaction WARNINGS and medicine alternatives.
//
// The dispense check is advisory UI; the authoritative safety gate runs inside
// the sale transaction on the server. Warnings are reference information and
// never block the sale by themselves.

const toList = (d) => (Array.isArray(d) ? d : (d?.items || []))

export default function PharmacyPosBar({ cartProducts = [], onContextChange }) {
  const { t } = useLocale()
  const [prescriptions, setPrescriptions] = useState([])
  const [pharmacists, setPharmacists] = useState([])
  const [prescriptionId, setPrescriptionId] = useState('')
  const [patientName, setPatientName] = useState('')
  const [patientPhone, setPatientPhone] = useState('')
  const [patientAge, setPatientAge] = useState('')
  const [doctorName, setDoctorName] = useState('')
  const [pharmacistId, setPharmacistId] = useState('')
  const [check, setCheck] = useState(null)
  const [busy, setBusy] = useState(false)

  const productIds = useMemo(() => cartProducts.map((p) => p?.id).filter(Boolean), [cartProducts])

  useEffect(() => {
    let alive = true
    api.get('/prescriptions', { params: { per_page: 50 } })
      .then((r) => { if (alive) setPrescriptions(toList(r.data?.data)) })
      .catch(() => { /* non-critical */ })
    return () => { alive = false }
  }, [])

  useEffect(() => {
    let alive = true
    api.get('/users', { params: { per_page: 100 } })
      .then((r) => {
        if (!alive) return
        const users = toList(r.data?.data)
        setPharmacists(users.filter((u) => u.is_pharmacist || u.role === 'admin' || u.role === 'super_owner'))
      })
      .catch(() => { /* non-critical */ })
    return () => { alive = false }
  }, [])

  const runCheck = useCallback(async () => {
    if (!productIds.length) { setCheck(null); return }
    setBusy(true)
    try {
      const r = await api.post('/pharmacy/dispense-check', {
        items: productIds.map((id) => ({ product_id: id })),
        ...(prescriptionId ? { prescription_id: Number(prescriptionId) } : {}),
      })
      setCheck(r.data?.data || null)
    } catch (e) {
      setCheck({ can_dispense: false, errors: [e.response?.data?.message || t('pharmacy.checkFailed')], interaction_warnings: [], alternatives: {} })
    } finally { setBusy(false) }
  }, [productIds, prescriptionId, t])

  // Re-run the safety check whenever the cart or prescription changes.
  useEffect(() => { runCheck() }, [runCheck])

  // Lift the dispensing context to the POS so the order payload carries it.
  useEffect(() => {
    onContextChange?.({
      prescriptionId: prescriptionId || null,
      patientName: patientName.trim() || null,
      patientPhone: patientPhone.trim() || null,
      patientAge: patientAge ? Number(patientAge) : null,
      doctorName: doctorName.trim() || null,
      pharmacistId: pharmacistId || null,
    })
  }, [prescriptionId, patientName, patientPhone, patientAge, doctorName, pharmacistId, onContextChange])

  const selected = prescriptions.find((p) => String(p.id) === String(prescriptionId))
  const warnings = check?.interaction_warnings || []
  const errors = check?.errors || []
  const alternatives = check?.alternatives || {}

  return (
    <div className="rounded-2xl bg-white p-3 ring-1 ring-slate-200 space-y-2">
      <div className="grid grid-cols-2 md:grid-cols-3 gap-2">
        <div className="md:col-span-3">
          <label className={labelCls} htmlFor="ph-rx">{t('pharmacy.prescription')}</label>
          <select id="ph-rx" value={prescriptionId} onChange={(e) => setPrescriptionId(e.target.value)} className={inputCls}>
            <option value="">{t('pharmacy.noPrescription')}</option>
            {prescriptions.map((p) => (
              <option key={p.id} value={p.id}>
                #{p.id} · {p.patient_name} · {p.verification_status === 'verified' ? t('medical.verified') : t('medical.unverified')}
                {p.can_repeat ? ` · ${t('pharmacy.refillsLeft')}: ${p.remaining_refills}` : ''}
              </option>
            ))}
          </select>
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-patient">{t('medical.patientName')}</label>
          <input id="ph-patient" value={patientName} onChange={(e) => setPatientName(e.target.value)} className={inputCls}
            placeholder={selected?.patient_name || ''} />
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-phone">{t('medical.patientPhone')}</label>
          <input id="ph-phone" value={patientPhone} onChange={(e) => setPatientPhone(e.target.value)} className={inputCls} />
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-age">{t('pharmacy.age')}</label>
          <input id="ph-age" type="number" min="0" max="150" value={patientAge} onChange={(e) => setPatientAge(e.target.value)} className={inputCls} />
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-doctor">{t('medical.doctor')}</label>
          <input id="ph-doctor" value={doctorName} onChange={(e) => setDoctorName(e.target.value)} className={inputCls}
            placeholder={selected?.doctor_name || ''} />
        </div>
        <div>
          <label className={labelCls} htmlFor="ph-pharmacist">{t('pharmacy.pharmacist')}</label>
          <select id="ph-pharmacist" value={pharmacistId} onChange={(e) => setPharmacistId(e.target.value)} className={inputCls}>
            <option value="">{t('pharmacy.self')}</option>
            {pharmacists.map((u) => <option key={u.id} value={u.id}>{u.name}</option>)}
          </select>
        </div>
      </div>

      {errors.length > 0 && (
        <div role="alert" className="rounded-xl bg-rose-50 px-3 py-2 text-xs font-medium text-rose-700 ring-1 ring-rose-200">
          {errors.map((e, i) => <p key={i}>{e}</p>)}
        </div>
      )}

      {warnings.length > 0 && (
        <div className="rounded-xl bg-amber-50 px-3 py-2 text-xs text-amber-800 ring-1 ring-amber-200">
          <p className="font-semibold mb-1">{t('pharmacy.interactionWarnings')}</p>
          {warnings.map((w, i) => (
            <p key={i}>
              <span className="font-semibold uppercase">{w.severity}</span> · {w.ingredient_a} + {w.ingredient_b}
              {w.description ? ` — ${w.description}` : ''}
              {w.source ? ` (${w.source})` : ''}
            </p>
          ))}
        </div>
      )}

      {Object.keys(alternatives).length > 0 && (
        <div className="rounded-xl bg-sky-50 px-3 py-2 text-xs text-sky-800 ring-1 ring-sky-200">
          <p className="font-semibold mb-1">{t('pharmacy.alternatives')}</p>
          {Object.entries(alternatives).map(([pid, list]) => (
            (list || []).length > 0 && (
              <p key={pid}>
                {list.map((a) => `${a.name} (${a.generic_name || a.strength || ''}) ${fmt(a.selling_price)}`).join(' · ')}
              </p>
            )
          ))}
        </div>
      )}

      {busy && <p className="text-[11px] text-slate-400">{t('pharmacy.checking')}</p>}
    </div>
  )
}
