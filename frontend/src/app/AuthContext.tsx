import {
  useCallback,
  useEffect,
  useMemo,
  useState,
  type ReactNode,
} from 'react';
import { ApiError } from '../services/api/apiError';
import { authService } from '../services/api/authService';
import type { AuthUser } from '../services/api/authTypes';
import { AuthContext } from './authContextValue';
import type { AuthContextValue, AuthStatus } from './authContextValue';

function asError(error: unknown): Error {
  return error instanceof Error
    ? error
    : new Error('An authentication request failed.');
}

function isUnauthenticated(error: unknown): boolean {
  return error instanceof ApiError && error.status === 401;
}

type AuthProviderProps = {
  children: ReactNode;
};

export function AuthProvider({ children }: AuthProviderProps) {
  const [user, setUser] = useState<AuthUser | null>(null);
  const [status, setStatus] = useState<AuthStatus>('loading');
  const [authenticationError, setAuthenticationError] = useState<Error | null>(
    null,
  );

  const refreshUser = useCallback(async (): Promise<void> => {
    try {
      const response = await authService.getCurrentUser();
      setUser(response.data);
      setStatus('authenticated');
      setAuthenticationError(null);
    } catch (error) {
      if (isUnauthenticated(error)) {
        setUser(null);
        setStatus('unauthenticated');
        setAuthenticationError(null);
        return;
      }

      setAuthenticationError(asError(error));
      throw error;
    }
  }, []);

  const login = useCallback(
    async (email: string, password: string): Promise<void> => {
      setAuthenticationError(null);

      try {
        await authService.login(email, password);
        const response = await authService.getCurrentUser();
        setUser(response.data);
        setStatus('authenticated');
        setAuthenticationError(null);
      } catch (error) {
        setAuthenticationError(asError(error));
        throw error;
      }
    },
    [],
  );

  /**
   * Retains local auth state on failure because the server session may remain active.
   */
  const logout = useCallback(async (): Promise<void> => {
    setAuthenticationError(null);

    try {
      await authService.logout();
      setUser(null);
      setStatus('unauthenticated');
      setAuthenticationError(null);
    } catch (error) {
      setAuthenticationError(asError(error));
      throw error;
    }
  }, []);

  const hasRole = useCallback(
    (role: string): boolean => user?.roles.includes(role) ?? false,
    [user],
  );

  const hasAnyRole = useCallback(
    (roles: string[]): boolean =>
      user ? roles.some((role) => user.roles.includes(role)) : false,
    [user],
  );

  useEffect(() => {
    void Promise.resolve()
      .then(refreshUser)
      .catch(() => undefined);
  }, [refreshUser]);

  const value = useMemo<AuthContextValue>(
    () => ({
      user,
      status,
      isAuthenticated: status === 'authenticated',
      authenticationError,
      login,
      logout,
      refreshUser,
      hasRole,
      hasAnyRole,
    }),
    [
      user,
      status,
      authenticationError,
      login,
      logout,
      refreshUser,
      hasRole,
      hasAnyRole,
    ],
  );

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>;
}
