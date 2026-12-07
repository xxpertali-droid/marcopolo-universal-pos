// Branch "view context" persisted in localStorage. Used by the admin topbar
// switcher and the branch-aware pages to default/filter on a specific branch.
export const BRANCH_KEY = 'marcopolo:branchContext'

export const getBranchContext = () => {
  const v = localStorage.getItem(BRANCH_KEY)
  return v ? Number(v) : null
}

export const setBranchContext = (id) => {
  if (id) localStorage.setItem(BRANCH_KEY, String(id))
  else localStorage.removeItem(BRANCH_KEY)
  window.dispatchEvent(new CustomEvent('marcopolo:branchChanged', { detail: { branchId: id ?? null } }))
}
