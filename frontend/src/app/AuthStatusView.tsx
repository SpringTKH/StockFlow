import { useState } from 'react';
import { useAuth } from './useAuth';

function AuthStatusView() {
  const { authenticationError, refreshUser } = useAuth();
  const [isRetrying, setIsRetrying] = useState(false);

  const handleRetry = async () => {
    setIsRetrying(true);

    try {
      await refreshUser();
    } catch {
      // AuthContext retains the error so this view can keep it visible.
    } finally {
      setIsRetrying(false);
    }
  };

  return (
    <main className="auth-state-page">
      <div className="auth-state-content">
        <div className="auth-brand" aria-label="StockFlow">
          <span className="brand-mark" aria-hidden="true">
            SF
          </span>
          <span className="brand-name">StockFlow</span>
        </div>
        <h1>
          {authenticationError
            ? 'Session check unavailable'
            : 'Checking your session'}
        </h1>
        <p className="page-description">
          {authenticationError
            ? 'StockFlow could not verify your session. Check your connection and try again.'
            : 'Please wait while StockFlow checks your sign-in status.'}
        </p>
        {authenticationError && (
          <button
            className="button button--primary"
            type="button"
            onClick={() => void handleRetry()}
            disabled={isRetrying}
          >
            {isRetrying ? 'Retrying...' : 'Try again'}
          </button>
        )}
      </div>
    </main>
  );
}

export default AuthStatusView;
