import { getEffectiveRoles, hasAnyEffectiveRole, PRODUCT_ROUTE_ROLES } from './authorization';
import type { AuthStatus } from './authContextValue';
import type { AuthUser } from '../services/api/authTypes';

export function getProductVisibility(status: AuthStatus, user: AuthUser | null) {
  const useApplicationLayout =
    status === 'authenticated' && getEffectiveRoles(user?.roles).length > 0;

  return {
    contextKey: status === 'authenticated' && user
      ? JSON.stringify([user.id, user.roles, user.account_country, user.default_currency])
      : 'public',
    useApplicationLayout,
    canManageProducts: useApplicationLayout &&
      hasAnyEffectiveRole(user?.roles, PRODUCT_ROUTE_ROLES.manage),
    canViewProductPrices: useApplicationLayout &&
      hasAnyEffectiveRole(user?.roles, PRODUCT_ROUTE_ROLES.internalView),
    customerCurrency: useApplicationLayout &&
      hasAnyEffectiveRole(user?.roles, ['Customer'])
      ? user?.default_currency ?? null
      : null,
  };
}
