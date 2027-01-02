import { describe, it, expect } from 'vitest'
import {
  ROLE_LABELS, ROLE_ORDER, ADMIN_ASSIGNABLE_ROLES, isSuperOwner,
  roleAtLeast, canAccessRoles, canAccessAllBranches,
} from '../utils/business.js'
import { homePath } from '../utils/home.js'

// Mirrors App\Support\RoleHierarchy::RANKS — the frontend and backend must
// agree on the exact role set and ordering, or the UI and API diverge.
const BACKEND_RANKS = [
  'customer', 'rider', 'restaurant_owner', 'cashier', 'staff', 'manager', 'admin', 'super_owner',
]

describe('role model matches the backend hierarchy', () => {
  it('defines a label for every backend role', () => {
    for (const role of BACKEND_RANKS) {
      expect(ROLE_LABELS[role]).toBeTruthy()
    }
    expect(Object.keys(ROLE_LABELS).length).toBe(BACKEND_RANKS.length)
  })

  it('orders roles lowest-privilege first (matching RoleHierarchy::all)', () => {
    expect(ROLE_ORDER).toEqual(BACKEND_RANKS)
  })

  it('lets an admin assign peers + subordinates but never super_owner', () => {
    expect(ADMIN_ASSIGNABLE_ROLES).toContain('admin')
    expect(ADMIN_ASSIGNABLE_ROLES).toContain('manager')
    expect(ADMIN_ASSIGNABLE_ROLES).toContain('cashier')
    expect(ADMIN_ASSIGNABLE_ROLES).toContain('rider')
    expect(ADMIN_ASSIGNABLE_ROLES).not.toContain('super_owner')
  })

  it('identifies the super owner by role', () => {
    expect(isSuperOwner({ role: 'super_owner' })).toBe(true)
    expect(isSuperOwner({ role: 'admin' })).toBe(false)
    expect(isSuperOwner(null)).toBe(false)
  })

  it('ranks roles so the super owner satisfies admin guards', () => {
    expect(roleAtLeast('super_owner', 'admin')).toBe(true)
    expect(roleAtLeast('admin', 'admin')).toBe(true)
    expect(roleAtLeast('manager', 'admin')).toBe(false)
    expect(roleAtLeast('cashier', 'cashier')).toBe(true)
    expect(roleAtLeast('cashier', 'admin')).toBe(false)
    expect(roleAtLeast(undefined, 'admin')).toBe(false)
  })

  it('passes route guards hierarchy-aware', () => {
    expect(canAccessRoles('super_owner', ['admin'])).toBe(true)
    expect(canAccessRoles('admin', ['admin'])).toBe(true)
    expect(canAccessRoles('cashier', ['cashier', 'admin'])).toBe(true)
    expect(canAccessRoles('staff', ['admin'])).toBe(false)
    expect(canAccessRoles('admin', [])).toBe(true)
  })

  it('lands admins and the super owner on the admin dashboard', () => {
    expect(homePath({ role: 'admin' })).toBe('/admin/dashboard')
    expect(homePath({ role: 'super_owner' })).toBe('/admin/dashboard')
    expect(homePath({ role: 'cashier' })).toBe('/pos')
    expect(homePath({ role: 'staff' })).toBe('/pos')
    expect(homePath({ role: 'manager' })).toBe('/pos')
    expect(homePath(null)).toBe('/login')
  })

  it('sends roles without POS/admin access to /no-access (no redirect loop)', () => {
    for (const role of ['customer', 'rider', 'restaurant_owner']) {
      expect(homePath({ role })).toBe('/no-access')
    }
  })

  it('grants All Branches access only to the super owner or unassigned users', () => {
    expect(canAccessAllBranches({ role: 'super_owner', branch_id: 3 })).toBe(true)
    expect(canAccessAllBranches({ role: 'admin', branch_id: null })).toBe(true)
    expect(canAccessAllBranches({ role: 'admin', branch_id: 3 })).toBe(false)
    expect(canAccessAllBranches({ role: 'cashier', branch_id: 3 })).toBe(false)
    expect(canAccessAllBranches({ role: 'cashier', branch_id: null })).toBe(true)
    expect(canAccessAllBranches(null)).toBe(false)
  })
})
