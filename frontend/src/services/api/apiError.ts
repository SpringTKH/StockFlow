export type BackendErrorDetails = {
  code?: string;
  message?: string;
  errors?: Record<string, string[]>;
  details?: Record<string, unknown>;
};

type ApiErrorOptions = {
  message: string;
  status: number;
  code?: string;
  details?: BackendErrorDetails;
  retryAfterSeconds?: number;
};

export class ApiError extends Error {
  readonly status: number;
  readonly code?: string;
  readonly details?: BackendErrorDetails;
  readonly retryAfterSeconds?: number;

  constructor({
    message,
    status,
    code,
    details,
    retryAfterSeconds,
  }: ApiErrorOptions) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
    this.retryAfterSeconds = retryAfterSeconds;
  }
}
