import { useState, type ReactNode } from 'react';
import { Navigate, useLocation } from 'react-router-dom';
import { useAuth } from './useAuth';
import AuthStatusView from './AuthStatusView';
import { hasAnyEffectiveRole, type CanonicalRole } from './authorization';

type ProtectedRouteProps = {
  children: ReactNode;
  allowedRoles?: readonly CanonicalRole[];
};

function ProtectedRoute({ children, allowedRoles }: ProtectedRouteProps) {
  const { user, status } = useAuth();
  const location = useLocation();
  const [wasAuthenticated, setWasAuthenticated] = useState(
    () => status === 'authenticated' && Boolean(user),
  );

  if (status === 'authenticated' && user && !wasAuthenticated) {
    setWasAuthenticated(true);
  }

  if (status === 'loading') {
    return <AuthStatusView />;
  }

  if (status === 'unauthenticated' || !user) {
    return (
      <Navigate
        to="/login"
        replace
        state={wasAuthenticated ? null : { from: location }}
      />
    );
  }

  if (
    allowedRoles &&
    !hasAnyEffectiveRole(user.roles, allowedRoles)
  ) {
    return <Navigate to="/unauthorized" replace state={{ from: location }} />;
  }

  return children;
}

export default ProtectedRoute;
