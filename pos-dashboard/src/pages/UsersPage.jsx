import { useCallback, useEffect, useState } from 'react'
import api from '../api/client.js'
import { useLocale } from '../i18n/LocaleContext.jsx'
import { useAuth } from '../context/AuthContext.jsx'
import { isSuperOwner, ROLE_LABELS, ROLE_ORDER, ADMIN_ASSIGNABLE_ROLES } from '../utils/business.js'
import { useSelectableTable } from '../hooks/useSelectableTable.js'
import { SelectionCheckbox } from '../components/SelectionCheckbox.jsx'
import { BulkSelectionToolbar } from '../components/BulkSelectionToolbar.jsx'
import { bulk } from '../utils/bulkApi.js'
import { ErrorBanner } from '../components/ui.jsx'

const emptyForm = { name: '', email: '', phone: '', password: '', password_confirmation: '', role: 'cashier' }

// Roles the acting user may assign. The Super Owner role is only offered to the
// Super Owner; the backend enforces the same rule on the API (RoleHierarchy).
// An admin may assign peers + subordinates (everything except super_owner).
function roleOptions(actingUser) {
  if (isSuperOwner(actingUser)) return ROLE_ORDER.map((r) => [r, ROLE_LABELS[r]])
  return ADMIN_ASSIGNABLE_ROLES.map((r) => [r, ROLE_LABELS[r]])
}

export default function UsersPage() {
  const { t } = useLocale()
  const { user: actingUser } = useAuth()
  const superOwner = isSuperOwner(actingUser)
  const [users, setUsers] = useState([])
  const [error, setError] = useState('')
  const [showForm, setShowForm] = useState(false)
  const [form, setForm] = useState(emptyForm)
  const [busy, setBusy] = useState(false)
  const [confirmDelete, setConfirmDelete] = useState(null)
  const [bulkBusy, setBulkBusy] = useState(false)

  // The super-owner account must never be included in a bulk status change —
  // only the super owner may alter it, and the backend enforces that per-row.
  // Users with a protected role are excluded from selectable rows.
  const selectableUsers = users.filter((u) => u.role !== 'super_owner')
  const sel = useSelectableTable({ rows: selectableUsers, getId: (u) => u.id })

  const load = useCallback(async () => {
    try {
      const r = await api.get('/users')
      setUsers(r.data.data)
      setError('')
    } catch (e) {
      setError(e.response?.data?.message || t('users.loadError'))
    }
  }, [t])

  useEffect(() => { load() }, [load])

  const update = async (user, payload) => {
    // The Super Owner account is fully protected: only the Super Owner may change
    // ANY of its fields (role, status, …), and no other role may grant the
    // super_owner role. The backend enforces this too — this is a UI guard so a
    // stale/badged control can never demote, deactivate or suspend the owner.
    if (user.role === 'super_owner' && !superOwner) {
      setError(t('users.onlySuperOwnerModify'))
      return
    }
    if (payload.role !== undefined) {
      if (payload.role === 'super_owner' && !superOwner) {
        setError(t('users.onlySuperOwnerGrant'))
        return
      }
    }
    try {
      await api.put(`/users/${user.id}`, payload)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('users.updateError'))
    }
  }

  const create = async (e) => {
    e.preventDefault()
    setBusy(true)
    setError('')
    try {
      await api.post('/users', form)
      setForm(emptyForm)
      setShowForm(false)
      await load()
    } catch (err) {
      const msg = err.response?.data?.errors
        ? Object.values(err.response.data.errors).flat().join(' · ')
        : err.response?.data?.message || t('users.createError')
      setError(msg)
    } finally {
      setBusy(false)
    }
  }

  const destroy = async (id) => {
    try {
      await api.delete(`/users/${id}`)
      setConfirmDelete(null)
      await load()
    } catch (e) {
      setError(e.response?.data?.message || t('users.deleteError'))
    }
  }

  const field = (k) => ({ value: form[k], onChange: (e) => setForm((f) => ({ ...f, [k]: e.target.value })) })

  const runBulk = async (action) => {
    setBulkBusy(true); setError('')
    try {
      await bulk('users', sel.selectedIds, action)
      sel.clear(); await load()
    } catch (e) {
      setError(e.response?.data?.message || t('bulk.error'))
    } finally { setBulkBusy(false) }
  }

  return (
    <div className="space-y-6">
      <div className="flex items-center justify-between">
        <div>
          <h2 className="text-lg font-bold text-slate-900">{t('users.title')}</h2>
          <p className="text-sm text-slate-500">{t('users.subtitle')}</p>
        </div>
        <button
          onClick={() => setShowForm((s) => !s)}
          className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 transition"
        >
          {showForm ? t('common.cancel') : t('users.addUser')}
        </button>
      </div>

      {error && <ErrorBanner message={error} />}

      <BulkSelectionToolbar
        {...sel.toolbarProps}
        actions={[
          { key: 'activate', label: t('bulk.activate'), icon: 'power', tone: 'default', onClick: () => runBulk('activate'), disabled: bulkBusy },
          { key: 'deactivate', label: t('bulk.deactivate'), icon: 'power', tone: 'default', onClick: () => runBulk('deactivate'), disabled: bulkBusy },
        ]}
      />

      {showForm && (
        <form onSubmit={create} className="bg-white rounded-2xl p-5 shadow-sm ring-1 ring-slate-200/60 grid grid-cols-1 sm:grid-cols-2 gap-4">
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('common.name')}</label>
            <input required {...field('name')} placeholder={t('users.namePlaceholder')} className="inp" />
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('common.email')}</label>
            <input required type="email" {...field('email')} placeholder="staff@marcopolo.test" className="inp" />
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('users.phoneOptional')}</label>
            <input {...field('phone')} placeholder="+1 555 000 0000" className="inp" />
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('users.role')}</label>
            <select {...field('role')} className="inp">
              {roleOptions(actingUser).map(([val, label]) => <option key={val} value={val}>{label}</option>)}
            </select>
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('users.password')}</label>
            <input required type="password" {...field('password')} placeholder={t('users.passwordPlaceholder')} className="inp" />
          </div>
          <div>
            <label className="block text-sm font-medium text-slate-700 mb-1">{t('users.confirmPassword')}</label>
            <input required type="password" {...field('password_confirmation')} placeholder={t('users.confirmPasswordPlaceholder')} className="inp" />
          </div>
          <div className="sm:col-span-2">
            <button type="submit" disabled={busy} className="rounded-xl bg-emerald-600 px-4 py-2.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-60 transition">
              {busy ? t('users.creating') : t('users.createUser')}
            </button>
          </div>
        </form>
      )}

      <div className="bg-white rounded-2xl shadow-sm ring-1 ring-slate-200/60 overflow-hidden">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead>
              <tr className="text-xs uppercase tracking-wide text-slate-400 border-b border-slate-100">
                <th className="px-5 py-3 font-medium w-10"><SelectionCheckbox {...sel.headerProps} label={t('bulk.selectAll')} /></th>
                <th className="px-5 py-3 font-medium">{t('common.name')}</th>
                <th className="px-5 py-3 font-medium">{t('common.email')}</th>
                <th className="px-5 py-3 font-medium hidden md:table-cell">{t('common.phone')}</th>
                <th className="px-5 py-3 font-medium">{t('users.role')}</th>
                <th className="px-5 py-3 font-medium">{t('common.status')}</th>
                <th className="px-5 py-3 font-medium text-right">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-slate-100">
              {users.map((u) => (
                <tr key={u.id} className={`hover:bg-slate-50 ${sel.isSelected(u.id) ? 'bg-navy-50/60' : ''}`}>
                  <td className="px-5 py-3">
                    {u.role !== 'super_owner' ? (
                      <SelectionCheckbox checked={sel.isSelected(u.id)} onChange={() => sel.toggle(u.id)} />
                    ) : (
                      <span className="inline-block h-4 w-4" aria-hidden="true" />
                    )}
                  </td>
                  <td className="px-5 py-3 font-medium text-slate-900">{u.name}</td>
                  <td className="px-5 py-3 text-slate-600">{u.email}</td>
                  <td className="px-5 py-3 text-slate-500 hidden md:table-cell">{u.phone || '—'}</td>
                  <td className="px-5 py-3">
                    {u.role === 'super_owner' ? (
                      <span className="inline-flex items-center gap-1 rounded-full bg-crimson-100 px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-crimson-700">
                        {t('users.superOwner')}
                        <span className="font-normal normal-case text-crimson-500">{t('users.superOwnerProtected')}</span>
                      </span>
                    ) : (
                      <select
                        value={u.role}
                        onChange={(e) => update(u, { role: e.target.value })}
                        className="rounded-lg border border-slate-200 px-2 py-1 text-xs"
                      >
                        {roleOptions(actingUser).map(([val, label]) => <option key={val} value={val}>{label}</option>)}
                      </select>
                    )}
                  </td>
                  <td className="px-5 py-3">
                    {u.role === 'super_owner' ? (
                      <span className="inline-flex items-center rounded-full bg-slate-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-slate-500">
                        {t('common.active')} · protected
                      </span>
                    ) : (
                      <select
                        value={u.status}
                        onChange={(e) => update(u, { status: e.target.value })}
                        className="rounded-lg border border-slate-200 px-2 py-1 text-xs"
                      >
                        <option value="active">{t('common.active')}</option>
                        <option value="inactive">{t('common.inactive')}</option>
                        <option value="suspended">{t('status.suspended')}</option>
                      </select>
                    )}
                  </td>
                  <td className="px-5 py-3 text-right">
                    {confirmDelete === u.id ? (
                      <span className="inline-flex gap-1">
                        <button onClick={() => destroy(u.id)} className="rounded-lg bg-red-600 px-2 py-1 text-xs font-semibold text-white hover:bg-red-700">{t('common.confirm')}</button>
                        <button onClick={() => setConfirmDelete(null)} className="rounded-lg bg-slate-100 px-2 py-1 text-xs text-slate-600 hover:bg-slate-200">{t('common.cancel')}</button>
                      </span>
                    ) : (
                      <button onClick={() => setConfirmDelete(u.id)} className="text-xs text-slate-400 hover:text-red-600">{t('common.delete')}</button>
                    )}
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </div>

      <style>{`.inp{width:100%;border-radius:.5rem;border:1px solid #e2e8f0;padding:.5rem .75rem;font-size:.875rem;outline:none}.inp:focus{box-shadow:0 0 0 2px #10b981}`}</style>
    </div>
  )
}
