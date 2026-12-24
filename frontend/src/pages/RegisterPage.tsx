import { useRef, useState, type FormEvent } from 'react';
import { Link, Navigate, useNavigate } from 'react-router-dom';
import { useAuth } from '../app/useAuth';
import { ApiError } from '../services/api/apiError';
import {
  SUPPORTED_COUNTRIES,
  type SupportedCountry,
} from '../services/api/authTypes';

type FieldErrors = {
  name?: string;
  email?: string;
  password?: string;
  country?: string;
};

const COUNTRY_LABELS: Record<SupportedCountry, string> = {
  MY: 'Malaysia (MY — MYR)',
  SG: 'Singapore (SG — SGD)',
  US: 'United States (US — USD)',
};

function utf8ByteLength(value: string): number {
  if (typeof TextEncoder !== 'undefined') {
    return new TextEncoder().encode(value).length;
  }
  return value.length;
}

function firstValidationError(
  error: ApiError,
  field: keyof FieldErrors,
): string | undefined {
  return error.details?.errors?.[field]?.[0];
}

function getRegisterError(error: unknown): {
  message: string;
  fields: FieldErrors;
} {
  if (error instanceof ApiError) {
    if (error.status === 409) {
      return {
        message: 'An account with this email already exists.',
        fields: { email: 'An account with this email already exists.' },
      };
    }

    if (error.status === 422) {
      const fields: FieldErrors = {
        name: firstValidationError(error, 'name'),
        email: firstValidationError(error, 'email'),
        password: firstValidationError(error, 'password'),
        country: firstValidationError(error, 'country'),
      };

      const hasFieldError = Object.values(fields).some(Boolean);
      return {
        message: hasFieldError
          ? 'Please review the highlighted fields.'
          : 'Please check your registration details and try again.',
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
          message: `Too many registration attempts. Please wait ${error.retryAfterSeconds} ${unit} and try again.`,
          fields: {},
        };
      }

      return {
        message: 'Too many registration attempts. Please wait a moment and try again.',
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
        message: 'Registration is temporarily unavailable. Please try again.',
        fields: {},
      };
    }
  }

  return {
    message: 'We could not complete registration. Please try again.',
    fields: {},
  };
}

function RegisterPage() {
  const { status, register } = useAuth();
  const navigate = useNavigate();
  const submitLock = useRef(false);

  const [name, setName] = useState('');
  const [email, setEmail] = useState('');
  const [password, setPassword] = useState('');
  const [country, setCountry] = useState<SupportedCountry>('MY');
  const [showPassword, setShowPassword] = useState(false);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formError, setFormError] = useState<string | null>(null);
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});

  if (status === 'authenticated') {
    return <Navigate to="/" replace />;
  }

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (submitLock.current) {
      return;
    }

    const normalizedName = name.trim();
    const normalizedEmail = email.trim();
    const errors: FieldErrors = {};

    if (!normalizedName) {
      errors.name = 'Full name is required.';
    } else if (normalizedName.length > 255) {
      errors.name = 'Full name must not exceed 255 characters.';
    }

    if (!normalizedEmail) {
      errors.email = 'Email is required.';
    } else if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(normalizedEmail)) {
      errors.email = 'Enter a valid email address.';
    }

    const charLen = Array.from(password).length;
    const byteLen = utf8ByteLength(password);
    if (!password) {
      errors.password = 'Password is required.';
    } else if (charLen < 12) {
      errors.password = 'Password must be at least 12 characters.';
    } else if (byteLen > 72) {
      errors.password = 'Password must not exceed 72 bytes.';
    }

    if (!SUPPORTED_COUNTRIES.includes(country)) {
      errors.country = 'Select a supported country.';
    }

    setFieldErrors(errors);
    setFormError(null);

    if (Object.keys(errors).length > 0) {
      return;
    }

    submitLock.current = true;
    setIsSubmitting(true);

    try {
      await register({
        name: normalizedName,
        email: normalizedEmail,
        password,
        country,
      });
      navigate('/', { replace: true });
    } catch (error) {
      const result = getRegisterError(error);
      setFormError(result.message);
      setFieldErrors(result.fields);
    } finally {
      submitLock.current = false;
      setIsSubmitting(false);
    }
  };

  return (
    <main className="auth-page">
      <section className="auth-card" aria-labelledby="register-title">
        <div className="auth-brand" aria-label="StockFlow">
          <span className="brand-mark" aria-hidden="true">
            SF
          </span>
          <span className="brand-name">StockFlow</span>
        </div>

        <div className="auth-heading">
          <p className="eyebrow">Customer Registration</p>
          <h1 id="register-title">Create account</h1>
          <p className="page-description">
            Register a customer account to manage saved addresses, shop the
            catalogue, and place orders.
          </p>
        </div>

        <form className="auth-form" noValidate onSubmit={handleSubmit}>
          {formError && (
            <p className="form-message form-message--error" role="alert">
              {formError}
            </p>
          )}

          <div className="form-field">
            <label htmlFor="register-name">Full name</label>
            <input
              id="register-name"
              name="name"
              type="text"
              autoComplete="name"
              maxLength={255}
              required
              value={name}
              aria-invalid={Boolean(fieldErrors.name)}
              aria-describedby={fieldErrors.name ? 'register-name-error' : undefined}
              onChange={(event) => {
                setName(event.target.value);
                setFieldErrors((current) => ({ ...current, name: undefined }));
                setFormError(null);
              }}
            />
            {fieldErrors.name && (
              <p className="field-message" id="register-name-error">
                {fieldErrors.name}
              </p>
            )}
          </div>

          <div className="form-field">
            <label htmlFor="register-email">Email</label>
            <input
              id="register-email"
              name="email"
              type="email"
              autoComplete="email"
              autoCapitalize="none"
              maxLength={255}
              required
              value={email}
              aria-invalid={Boolean(fieldErrors.email)}
              aria-describedby={fieldErrors.email ? 'register-email-error' : undefined}
              onChange={(event) => {
                setEmail(event.target.value);
                setFieldErrors((current) => ({ ...current, email: undefined }));
                setFormError(null);
              }}
            />
            {fieldErrors.email && (
              <p className="field-message" id="register-email-error">
                {fieldErrors.email}
              </p>
            )}
          </div>

          <div className="form-field">
            <label htmlFor="register-password">
              Password (min 12 characters, max 72 bytes)
            </label>
            <div className="password-field">
              <input
                id="register-password"
                name="password"
                type={showPassword ? 'text' : 'password'}
                autoComplete="new-password"
                required
                value={password}
                aria-invalid={Boolean(fieldErrors.password)}
                aria-describedby={
                  fieldErrors.password ? 'register-password-error' : undefined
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
              <p className="field-message" id="register-password-error">
                {fieldErrors.password}
              </p>
            )}
          </div>

          <div className="form-field">
            <label htmlFor="register-country">Account Country</label>
            <select
              id="register-country"
              name="country"
              required
              value={country}
              aria-invalid={Boolean(fieldErrors.country)}
              aria-describedby={
                fieldErrors.country ? 'register-country-error' : undefined
              }
              onChange={(event) => {
                setCountry(event.target.value as SupportedCountry);
                setFieldErrors((current) => ({ ...current, country: undefined }));
                setFormError(null);
              }}
            >
              {SUPPORTED_COUNTRIES.map((code) => (
                <option key={code} value={code}>
                  {COUNTRY_LABELS[code]}
                </option>
              ))}
            </select>
            {fieldErrors.country && (
              <p className="field-message" id="register-country-error">
                {fieldErrors.country}
              </p>
            )}
          </div>

          <button
            className="button button--primary auth-submit"
            type="submit"
            disabled={isSubmitting}
          >
            {isSubmitting ? 'Creating account...' : 'Create account'}
          </button>
        </form>

        <p className="auth-footer">
          Already have an account? <Link to="/login">Sign in</Link>
        </p>
      </section>
    </main>
  );
}

export default RegisterPage;
