export const CANONICAL_ROLES = [
  'Admin',
  'Manager',
  'Staff',
  'Viewer',
  'Customer',
] as const;

export type CanonicalRole = (typeof CANONICAL_ROLES)[number];

export const PRODUCT_ROUTE_ROLES = {
  internalView: ['Admin', 'Manager', 'Staff', 'Viewer'],
  manage: ['Admin', 'Manager'],
} as const satisfies Record<string, readonly CanonicalRole[]>;

export const INVENTORY_ROUTE_ROLES = {
  view: ['Admin', 'Manager', 'Staff', 'Viewer'],
  stockInOut: ['Admin', 'Manager', 'Staff'],
  stockAdjustment: ['Admin', 'Manager'],
} as const satisfies Record<string, readonly CanonicalRole[]>;

const canonicalRoleSet: ReadonlySet<string> = new Set(CANONICAL_ROLES);

function isCanonicalRole(role: string): role is CanonicalRole {
  return canonicalRoleSet.has(role);
}

export function getEffectiveRoles(
  assignedRoles: readonly string[] | null | undefined,
): readonly CanonicalRole[] {
  if (!assignedRoles || assignedRoles.length === 0) {
    return [];
  }

  if (assignedRoles.length === 1 && isCanonicalRole(assignedRoles[0])) {
    return [assignedRoles[0]];
  }

  if (
    assignedRoles.length === 2 &&
    new Set(assignedRoles).size === 2 &&
    assignedRoles.includes('Admin') &&
    assignedRoles.includes('Manager')
  ) {
    return ['Admin', 'Manager'];
  }

  return [];
}

export function hasAnyEffectiveRole(
  assignedRoles: readonly string[] | null | undefined,
  allowedRoles: readonly CanonicalRole[],
): boolean {
  const effectiveRoles = getEffectiveRoles(assignedRoles);

  return effectiveRoles.some((role) => allowedRoles.includes(role));
}
