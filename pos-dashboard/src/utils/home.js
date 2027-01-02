// Role-based home route. Admins (and the super owner, who ranks above admin)
// land on the admin dashboard; cashiers and above (cashier, staff, manager)
// land on the dedicated POS. Roles below cashier (customer, rider,
// restaurant_owner) have no POS/admin access and land on /no-access — landing
// them on /pos would bounce them back here in an infinite redirect loop.
import { roleAtLeast } from './business.js'

export const NO_ACCESS_PATH = '/no-access'

export function homePath(user) {
  if (!user) return '/login'
  if (roleAtLeast(user.role, 'admin')) return '/admin/dashboard'
  if (roleAtLeast(user.role, 'cashier')) return '/pos'
  return NO_ACCESS_PATH
}
