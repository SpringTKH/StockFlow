export type BackendErrorDetails = {
  code?: string;
  message?: string;
  errors?: Record<string, string[]>;
};

type ApiErrorOptions = {
  message: string;
  status: number;
  code?: string;
  details?: BackendErrorDetails;
};

export class ApiError extends Error {
  readonly status: number;
  readonly code?: string;
  readonly details?: BackendErrorDetails;

  constructor({ message, status, code, details }: ApiErrorOptions) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.details = details;
  }
}
