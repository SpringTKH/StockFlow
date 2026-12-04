import { useEffect, useRef, useState, type FormEvent } from 'react';
import { useAuth } from '../app/useAuth';
import { hasAnyEffectiveRole } from '../app/authorization';
import {
  archiveCategory,
  createCategory,
  getCategories,
  reactivateCategory,
  updateCategory,
} from '../services/api/categoryService';
import type { Category } from '../services/api/categoryTypes';
import { ApiError } from '../services/api/apiError';

type CategoryListState =
  | { status: 'loading' }
  | { status: 'success'; categories: Category[] }
  | { status: 'error'; message: string };

type CategoryFormMode =
  | { type: 'create' }
  | { type: 'edit'; category: Category };

type CategoryFeedback = {
  type: 'success' | 'error';
  message: string;
};

type LifecycleAction = 'archive' | 'reactivate';

type LifecycleOperation = {
  categoryId: number;
  action: LifecycleAction;
  phase: 'confirm' | 'pending';
};

type CategoryFormProps = {
  mode: CategoryFormMode;
  onCancel: () => void;
  onSave: (name: string) => Promise<void>;
};

function useMountedRef() {
  const mounted = useRef(false);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
    };
  }, []);

  return mounted;
}

function getListErrorMessage(error: unknown): string {
  if (!(error instanceof ApiError)) {
    return 'Categories could not be loaded. Check your connection and try again.';
  }

  if (error.status === 401) {
    return 'Your session may have expired. Sign in again to view Categories.';
  }

  if (error.status === 403) {
    return 'You do not have permission to view Categories.';
  }

  if (error.status === 404) {
    return 'The Categories resource is not available.';
  }

  return 'Categories could not be loaded. Check your connection and try again.';
}

function getFormError(error: unknown): {
  fieldError?: string;
  message: string;
} {
  if (!(error instanceof ApiError)) {
    return {
      message: 'The Category could not be saved. Check your connection and try again.',
    };
  }

  if (error.status === 401) {
    return {
      message: 'Your session may have expired. Please sign in again.',
    };
  }

  if (error.status === 403) {
    return {
      message: 'You do not have permission to manage Categories.',
    };
  }

  if (error.status === 404) {
    return {
      message: 'This Category is no longer available. Refresh the list and try again.',
    };
  }

  if (error.status === 409) {
    return {
      message: 'An active Category already uses this name.',
    };
  }

  if (error.status === 422) {
    const nameError = error.details?.errors?.name?.[0];
    const otherErrors = Object.entries(error.details?.errors ?? {})
      .filter(([field]) => field !== 'name')
      .flatMap(([, messages]) => messages);

    return {
      fieldError: nameError,
      message:
        otherErrors[0] ??
        (nameError ? '' : error.details?.message ?? 'Please check the Category name.'),
    };
  }

  return {
    message: 'The Category could not be saved. Check your connection and try again.',
  };
}

function getLifecycleErrorMessage(
  error: unknown,
  action: LifecycleAction,
): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Please sign in again.';
    }

    if (error.status === 403) {
      return 'You do not have permission to manage Categories.';
    }

    if (error.status === 404) {
      return 'This Category is no longer available. Refresh the list and try again.';
    }

    if (error.status === 409 && action === 'reactivate') {
      return 'This Category cannot be reactivated because another active Category already uses its name.';
    }

    if (error.status === 409) {
      return 'This Category could not be archived because of a conflict. Refresh the list and try again.';
    }
  }

  const actionLabel = action === 'archive' ? 'archived' : 'reactivated';
  return `The Category could not be ${actionLabel}. Check your connection and try again.`;
}

function CategoryForm({ mode, onCancel, onSave }: CategoryFormProps) {
  const mounted = useMountedRef();
  const [name, setName] = useState(
    mode.type === 'edit' ? mode.category.name : '',
  );
  const [fieldError, setFieldError] = useState<string>();
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const submitLock = useRef(false);
  const title = mode.type === 'create' ? 'Create Category' : 'Edit Category';

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();

    if (submitLock.current) {
      return;
    }

    const trimmedName = name.trim();
    if (!trimmedName) {
      setFieldError('Category name is required.');
      setFormError('');
      return;
    }

    if (Array.from(trimmedName).length > 255) {
      setFieldError('Category name must be 255 characters or fewer.');
      setFormError('');
      return;
    }

    submitLock.current = true;
    setIsSubmitting(true);
    setFieldError(undefined);
    setFormError('');

    try {
      await onSave(trimmedName);
    } catch (error) {
      if (mounted.current) {
        const result = getFormError(error);
        setFieldError(result.fieldError);
        setFormError(result.message);
      }
    } finally {
      submitLock.current = false;
      if (mounted.current) {
        setIsSubmitting(false);
      }
    }
  };

  return (
    <form
      className="category-form"
      aria-labelledby="category-form-heading"
      noValidate
      onSubmit={(event) => void handleSubmit(event)}
    >
      <h3 id="category-form-heading">{title}</h3>
      {formError && (
        <p className="form-message form-message--error" role="alert">
          {formError}
        </p>
      )}
      <div className="form-field">
        <label htmlFor="category-name">Category name</label>
        <input
          id="category-name"
          name="name"
          type="text"
          required
          value={name}
          aria-invalid={Boolean(fieldError)}
          aria-describedby={fieldError ? 'category-name-error' : undefined}
          onChange={(event) => {
            setName(event.target.value);
            setFieldError(undefined);
            setFormError('');
          }}
        />
        {fieldError && (
          <p className="field-message" id="category-name-error" role="alert">
            {fieldError}
          </p>
        )}
      </div>
      <div className="category-form__actions">
        <button
          className="button button--primary"
          type="submit"
          disabled={isSubmitting}
        >
          {isSubmitting ? 'Saving...' : 'Save'}
        </button>
        <button
          className="button button--secondary"
          type="button"
          onClick={onCancel}
          disabled={isSubmitting}
        >
          Cancel
        </button>
      </div>
    </form>
  );
}

function CategoriesPage() {
  const { user } = useAuth();
  const mounted = useMountedRef();
  const canManageCategories = hasAnyEffectiveRole(user?.roles, ['Admin', 'Manager']);
  const [listState, setListState] = useState<CategoryListState>({
    status: 'loading',
  });
  const [retryCount, setRetryCount] = useState(0);
  const [formMode, setFormMode] = useState<CategoryFormMode | null>(null);
  const [feedback, setFeedback] = useState<CategoryFeedback>();
  const [lifecycleOperation, setLifecycleOperation] =
    useState<LifecycleOperation | null>(null);
  const lifecycleLock = useRef(false);
  const refreshAfterMutation = useRef(false);

  useEffect(() => {
    let active = true;

    void getCategories()
      .then(({ data }) => {
        if (active) {
          refreshAfterMutation.current = false;
          setListState({ status: 'success', categories: data });
        }
      })
      .catch((error: unknown) => {
        if (active) {
          const errorMessage = getListErrorMessage(error);
          const message = refreshAfterMutation.current
            ? `The Category change succeeded, but the list could not be refreshed. ${errorMessage}`
            : errorMessage;
          refreshAfterMutation.current = false;
          setListState({ status: 'error', message });
        }
      });

    return () => {
      active = false;
    };
  }, [retryCount]);

  const handleRetry = () => {
    setListState({ status: 'loading' });
    setRetryCount((count) => count + 1);
  };

  const refreshAfterSuccessfulMutation = (message: string) => {
    refreshAfterMutation.current = true;
    setFeedback({ type: 'success', message });
    setListState({ status: 'loading' });
    setRetryCount((count) => count + 1);
  };

  const handleSave = async (name: string) => {
    if (!formMode) {
      return;
    }

    if (formMode.type === 'create') {
      await createCategory({ name });
    } else {
      await updateCategory(formMode.category.id, { name });
    }

    if (!mounted.current) {
      return;
    }

    setFormMode(null);
    refreshAfterSuccessfulMutation(
      formMode.type === 'create'
        ? 'Category created successfully.'
        : 'Category updated successfully.',
    );
  };

  const handleLifecycleConfirmation = async () => {
    const operation = lifecycleOperation;
    if (
      !canManageCategories ||
      !operation ||
      operation.phase !== 'confirm' ||
      lifecycleLock.current
    ) {
      return;
    }

    lifecycleLock.current = true;
    setLifecycleOperation({ ...operation, phase: 'pending' });
    try {
      if (operation.action === 'archive') {
        await archiveCategory(operation.categoryId);
      } else {
        await reactivateCategory(operation.categoryId);
      }

      if (!mounted.current) {
        return;
      }

      setLifecycleOperation(null);
      refreshAfterSuccessfulMutation(
        operation.action === 'archive'
          ? 'Category archived successfully.'
          : 'Category reactivated successfully.',
      );
    } catch (error) {
      if (!mounted.current) {
        return;
      }

      setLifecycleOperation(null);
      setFeedback({
        type: 'error',
        message: getLifecycleErrorMessage(error, operation.action),
      });
    } finally {
      lifecycleLock.current = false;
    }
  };

  return (
    <section className="page category-page" aria-labelledby="categories-heading">
      <div className="page-heading">
        <div className="category-page__title">
          <div>
            <p className="eyebrow">Organization</p>
            <h2 id="categories-heading">Category list</h2>
            <p className="page-description">
              View the Categories currently available in StockFlow.
            </p>
          </div>
          {canManageCategories && !formMode && !lifecycleOperation && (
            <button
              className="button button--primary"
              type="button"
              onClick={() => {
                setFeedback(undefined);
                setFormMode({ type: 'create' });
              }}
            >
              Create Category
            </button>
          )}
        </div>
      </div>

      {feedback && (
        <p
          className={`category-feedback category-feedback--${feedback.type}`}
          role={feedback.type === 'success' ? 'status' : 'alert'}
        >
          {feedback.message}
        </p>
      )}

      {formMode && canManageCategories && (
        <CategoryForm
          key={formMode.type === 'create' ? 'create' : `edit-${formMode.category.id}`}
          mode={formMode}
          onCancel={() => setFormMode(null)}
          onSave={handleSave}
        />
      )}

      {listState.status === 'loading' && (
        <p className="category-state" role="status">
          Loading Categories...
        </p>
      )}

      {listState.status === 'error' && (
        <div className="category-state category-state--error" role="alert">
          <p>{listState.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={handleRetry}
          >
            Retry
          </button>
        </div>
      )}

      {listState.status === 'success' && listState.categories.length === 0 && (
        <p className="category-state">
          No Categories are available yet.
        </p>
      )}

      {listState.status === 'success' && listState.categories.length > 0 && (
        <div className="category-table-wrap">
          <table className="category-table">
            <thead>
              <tr>
                <th scope="col">Category</th>
                <th scope="col">Status</th>
                {canManageCategories && <th scope="col">Actions</th>}
              </tr>
            </thead>
            <tbody>
              {listState.categories.map((category) => (
                <tr key={category.id}>
                  <th scope="row">{category.name}</th>
                  <td>
                    <span
                      className={`category-status${category.is_active === false ? ' category-status--archived' : ''}`}
                    >
                      {category.is_active === false ? 'Archived' : 'Active'}
                    </span>
                  </td>
                  {canManageCategories && (
                    <td>
                      <div className="category-row-actions">
                        <button
                          className="button button--secondary"
                          type="button"
                          onClick={() => {
                            setFeedback(undefined);
                            setFormMode({ type: 'edit', category });
                          }}
                          disabled={formMode !== null || lifecycleOperation !== null}
                        >
                          Edit
                        </button>
                        <button
                          className="button button--secondary"
                          type="button"
                          onClick={() => {
                            setFeedback(undefined);
                            setLifecycleOperation({
                              categoryId: category.id,
                              action:
                                category.is_active === false
                                  ? 'reactivate'
                                  : 'archive',
                              phase: 'confirm',
                            });
                          }}
                          disabled={formMode !== null || lifecycleOperation !== null}
                        >
                          {lifecycleOperation?.categoryId === category.id &&
                            lifecycleOperation.phase === 'pending'
                            ? lifecycleOperation.action === 'archive'
                              ? 'Archiving...'
                              : 'Reactivating...'
                            : category.is_active === false
                              ? 'Reactivate'
                              : 'Archive'}
                        </button>
                        {lifecycleOperation?.categoryId === category.id &&
                          lifecycleOperation.phase === 'confirm' && (
                            <div
                              className="category-confirmation"
                              role="group"
                              aria-label={`Confirm ${lifecycleOperation.action} ${category.name}`}
                            >
                              <p>
                                {lifecycleOperation.action === 'archive'
                                  ? `Archive ${category.name}? Associated Products will not be deleted.`
                                  : `Reactivate ${category.name}?`}
                              </p>
                              <button
                                className="button button--primary"
                                type="button"
                                onClick={() => void handleLifecycleConfirmation()}
                              >
                                {lifecycleOperation.action === 'archive'
                                  ? 'Confirm Archive'
                                  : 'Confirm Reactivation'}
                              </button>
                              <button
                                className="button button--secondary"
                                type="button"
                                onClick={() => setLifecycleOperation(null)}
                              >
                                Cancel
                              </button>
                            </div>
                          )}
                      </div>
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </section>
  );
}

export default CategoriesPage;
