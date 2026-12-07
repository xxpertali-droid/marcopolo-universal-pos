// Role-based home route. Admins (and the super owner, who ranks above admin)
// land on the admin dashboard; cashiers and below land on the dedicated POS.
import { roleAtLeast } from './business.js'

export function homePath(user) {
  if (!user) return '/login'
  return roleAtLeast(user.role, 'admin') ? '/admin/dashboard' : '/pos'
}
