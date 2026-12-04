import { useEffect, useState } from 'react';
import { Navigate } from 'react-router-dom';
import { useAuth } from '../app/useAuth';
import { apiClient } from '../services/api/apiClient';
import { ApiError } from '../services/api/apiError';

type HealthResponse = {
  status: 'ok';
  application: 'StockFlow';
};

type HealthState =
  | { status: 'loading' }
  | { status: 'connected'; data: HealthResponse }
  | { status: 'error'; error: ApiError };

function HomePage() {
  const { user } = useAuth();
  const [health, setHealth] = useState<HealthState>({ status: 'loading' });

  const checkHealth = async () => {
    try {
      const data = await apiClient.get<HealthResponse>('/health');
      setHealth({ status: 'connected', data });
    } catch (error) {
      if (error instanceof ApiError) {
        setHealth({ status: 'error', error });
      } else {
        setHealth({
          status: 'error',
          error: new ApiError({
            message: 'The API request could not be completed.',
            status: 0,
          }),
        });
      }
    }
  };

  useEffect(() => {
    let active = true;

    void (async () => {
      try {
        const data = await apiClient.get<HealthResponse>('/health');
        if (active) {
          setHealth({ status: 'connected', data });
        }
      } catch (error) {
        if (!active) {
          return;
        }

        if (error instanceof ApiError) {
          setHealth({ status: 'error', error });
        } else {
          setHealth({
            status: 'error',
            error: new ApiError({
              message: 'The API request could not be completed.',
              status: 0,
            }),
          });
        }
      }
    })();

    return () => {
      active = false;
    };
  }, []);

  if (!user) {
    return <Navigate to="/login" replace />;
  }

  return (
    <section className="page">
      <div className="page-heading">
        <p className="eyebrow">StockFlow workspace</p>
        <h1>Welcome, {user.name}</h1>
        <p className="page-description">{user.email}</p>
      </div>

      <div className="status-card profile-card">
        <div>
          <p className="status-label">Your roles</p>
          <ul className="role-list" aria-label="Assigned roles">
            {user.roles.map((role) => (
              <li className="role-chip" key={role}>
                {role}
              </li>
            ))}
          </ul>
        </div>
      </div>

      <div className="status-card" aria-live="polite">
        <div>
          <p className="status-label">Backend API</p>
          {health.status === 'loading' && (
            <p className="status-value">Checking connection...</p>
          )}
          {health.status === 'connected' && (
            <p className="status-value status-value--connected">
              Connected — {health.data.application}
            </p>
          )}
          {health.status === 'error' && (
            <p className="status-value status-value--error">
              {health.error.message}
              {health.error.status > 0 ? ` (HTTP ${health.error.status})` : ''}
            </p>
          )}
        </div>
        <button
          type="button"
          className="button button--secondary"
          onClick={() => {
            setHealth({ status: 'loading' });
            void checkHealth();
          }}
          disabled={health.status === 'loading'}
        >
          Retry
        </button>
      </div>
    </section>
  );
}

export default HomePage;
