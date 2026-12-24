import { useRef, useState, type FormEvent } from 'react';
import { Link, Navigate, useLocation, useNavigate } from 'react-router-dom';
import { ApiError } from '../services/api/apiError';
import { useAuth } from '../app/useAuth';

type FieldErrors = {
  email?: string;
  password?: string;
};

function getReturnPath(state: unknown): string {
  if (typeof state !== 'object' || state === null || !('from' in state)) {
    return '/';
  }

  const from = state.from;
  if (
    typeof from !== 'object' ||
    from === null ||
    !('pathname' in from) ||
    typeof from.pathname !== 'string' ||
    !from.pathname.startsWith('/') ||
    from.pathname.startsWith('//') ||
    from.pathname.startsWith('/\\') ||
    from.pathname === '/login' ||
    from.pathname === '/unauthorized'
  ) {
    return '/';
  }

  const search =
    'search' in from &&
    typeof from.search === 'string' &&
    from.search.startsWith('?')
      ? from.search
      : '';
  const hash =
    'hash' in from &&
    typeof from.hash === 'string' &&
    from.hash.startsWith('#')
      ? from.hash
      : '';

  return `${from.pathname}${search}${hash}`;
}

function firstValidationError(error: ApiError, field: string): string | undefined {
  return error.details?.errors?.[field]?.[0];
}

function getLoginError(error: unknown): {
  message: string;
  fields: FieldErrors;
} {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return {
        message: 'The email or password is incorrect.',
        fields: {},
      };
    }

    if (error.status === 422) {
      const fields = {
        email: firstValidationError(error, 'email'),
        password: firstValidationError(error, 'password'),
      };

      return {
        message:
          fields.email || fields.password
            ? 'Please review the highlighted fields.'
            : 'Please check your details and try again.',
        fields,
      };
    }

    if (error.status === 429) {
      if (
        typeof error.retryAfterSeconds === 'number' &&
        error.retryAfterSeconds > 0
      ) {
        const unit = error.retryAfterSeconds === 1 ? 'second' : 'seconds';

        return {
          message: `Too many sign-in attempts. Please wait ${error.retryAfterSeconds} ${unit} and try again.`,
          fields: {},
        };
      }

      return {
        message: 'Too many sign-in attempts. Please wait a moment and try again.',
        fields: {},
      };
    }

    if (error.status === 0) {
      return {
        message: 'Unable to reach StockFlow. Check your connection and try again.',
        fields: {},
      };
    }

    if (error.status >= 500) {
      return {
        message: 'Sign in is temporarily unavailable. Please try again.',
        fields: {},
      };
    }
  }

  return {
    message: 'We could not sign you in. Please try again.',
    fields: {},
  };
}

function LoginPage() {
  const { status, login } = useAuth();
  const location = useLocation();
  const navigate = useNavigate();
  const returnPath = getReturnPath(location.state);
  const submitLock = useRef(false);
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [showPassword, setShowPassword] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});

  if (status === 'authenticated') {
    return <Navigate to={returnPath} replace />;
  }

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    if (submitLock.current) {
      return;
    }

    const normalizedEmail = email.trim();
    const errors: FieldErrors = {};

    if (!normalizedEmail) {
      errors.email = 'Email is required.';
    } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(normalizedEmail)) {
      errors.email = 'Enter a valid email address.';
    }

    if (!password.trim()) {
      errors.password = 'Password is required.';
    }

    setFieldErrors(errors);
    setFormError(null);

    if (Object.keys(errors).length > 0) {
      return;
    }

    submitLock.current = true;
    setIsSubmitting(true);

    try {
      await login(normalizedEmail, password);
      navigate(returnPath, { replace: true });
    } catch (error) {
      const result = getLoginError(error);
      setFormError(result.message);
      setFieldErrors(result.fields);
    } finally {
      submitLock.current = false;
      setIsSubmitting(false);
    }
  };

  return (
    <main className="auth-page">
      <section className="auth-card" aria-labelledby="login-title">
        <div className="auth-brand" aria-label="StockFlow">
          <span className="brand-mark" aria-hidden="true">
            SF
          </span>
          <span className="brand-name">StockFlow</span>
        </div>

        <div className="auth-heading">
          <p className="eyebrow">Inventory and order management</p>
          <h1 id="login-title">Sign in</h1>
          <p className="page-description">
            Sign in to continue to your StockFlow workspace.
          </p>
        </div>

        <form className="auth-form" noValidate onSubmit={handleSubmit}>
          {formError && (
            <p className="form-message form-message--error" role="alert">
              {formError}
            </p>
          )}

          <div className="form-field">
            <label htmlFor="login-email">Email</label>
            <input
              id="login-email"
              name="email"
              type="email"
              autoComplete="email"
              autoCapitalize="none"
              required
              value={email}
              aria-invalid={Boolean(fieldErrors.email)}
              aria-describedby={fieldErrors.email ? 'login-email-error' : undefined}
              onChange={(event) => {
                setEmail(event.target.value);
                setFieldErrors((current) => ({ ...current, email: undefined }));
                setFormError(null);
              }}
            />
            {fieldErrors.email && (
              <p className="field-message" id="login-email-error">
                {fieldErrors.email}
              </p>
            )}
          </div>

          <div className="form-field">
            <label htmlFor="login-password">Password</label>
            <div className="password-field">
              <input
                id="login-password"
                name="password"
                type={showPassword ? 'text' : 'password'}
                autoComplete="current-password"
                required
                value={password}
                aria-invalid={Boolean(fieldErrors.password)}
                aria-describedby={
                  fieldErrors.password ? 'login-password-error' : undefined
                }
                onChange={(event) => {
                  setPassword(event.target.value);
                  setFieldErrors((current) => ({
                    ...current,
                    password: undefined,
                  }));
                  setFormError(null);
                }}
              />
              <button
                className="password-toggle"
                type="button"
                aria-label={showPassword ? 'Hide password' : 'Show password'}
                aria-pressed={showPassword}
                onClick={() => setShowPassword((visible) => !visible)}
              >
                {showPassword ? 'Hide' : 'Show'}
              </button>
            </div>
            {fieldErrors.password && (
              <p className="field-message" id="login-password-error">
                {fieldErrors.password}
              </p>
            )}
          </div>

          <button
            className="button button--primary auth-submit"
            type="submit"
            disabled={isSubmitting}
          >
            {isSubmitting ? 'Signing in...' : 'Sign in'}
          </button>
        </form>

        <p className="auth-footer">
          New customer? <Link to="/register">Create an account</Link>
        </p>
      </section>
    </main>
  );
}

export default LoginPage;
