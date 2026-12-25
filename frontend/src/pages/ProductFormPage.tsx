import {
  useEffect,
  useRef,
  useState,
  type ChangeEvent,
  type FormEvent,
} from 'react';
import { Link, Navigate, useNavigate, useParams } from 'react-router-dom';
import { hasAnyEffectiveRole, PRODUCT_ROUTE_ROLES } from '../app/authorization';
import { useAuth } from '../app/useAuth';
import ProductImage from '../components/ProductImage';
import { ApiError } from '../services/api/apiError';
import { getCategories } from '../services/api/categoryService';
import type { Category } from '../services/api/categoryTypes';
import { validateProductImageFile } from '../services/api/productImageValidation';
import {
  createProduct,
  deleteProductImage,
  getProduct,
  isManagedProductImageKey,
  updateProduct,
  uploadProductImage,
} from '../services/api/productService';
import type {
  Product,
  ProductCreatePayload,
  ProductUpdatePayload,
} from '../services/api/productTypes';

type ProductFormMode =
  | { type: 'create' }
  | { type: 'edit'; productId: string };

type FormValues = {
  name: string;
  sku: string;
  categoryId: string;
  description: string;
  imageReference: string;
};

type ProductField =
  | 'name'
  | 'sku'
  | 'category_id'
  | 'description'
  | 'image_reference';

type FieldErrors = Partial<Record<ProductField, string>>;

type LoadedFormData = {
  categories: Category[];
  product: Product | null;
};

type FormLoadState =
  | { status: 'loading' }
  | { status: 'error'; message: string }
  | ({ status: 'ready' } & LoadedFormData);

type FormLoadRequest = {
  key: string;
  promise: Promise<LoadedFormData>;
};

const initialValues: FormValues = {
  name: '',
  sku: '',
  categoryId: '',
  description: '',
  imageReference: '',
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

async function loadFormData(mode: ProductFormMode): Promise<LoadedFormData> {
  if (mode.type === 'create') {
    const response = await getCategories();
    return { categories: response.data, product: null };
  }

  const [productResponse, categoryResponse] = await Promise.all([
    getProduct(mode.productId),
    getCategories(),
  ]);
  return {
    categories: categoryResponse.data,
    product: productResponse.data,
  };
}

function getLoadErrorMessage(error: unknown, mode: ProductFormMode): string {
  if (error instanceof ApiError && error.status === 401) {
    return 'Your session may have expired. Please sign in again.';
  }

  if (error instanceof ApiError && error.status === 403) {
    return 'You do not have permission to manage Products.';
  }

  if (error instanceof ApiError && error.status === 404) {
    return mode.type === 'edit'
      ? 'This Product or one of its Categories is no longer available.'
      : 'Categories are not available.';
  }

  return mode.type === 'edit'
    ? 'Product details could not be loaded. Check your connection and try again.'
    : 'Categories could not be loaded. Check your connection and try again.';
}

function getSaveError(error: unknown, mode: ProductFormMode): {
  fieldErrors: FieldErrors;
  message: string;
} {
  if (!(error instanceof ApiError)) {
    return {
      fieldErrors: {},
      message: 'The Product could not be saved. Check your connection and try again.',
    };
  }

  if (error.status === 401) {
    return {
      fieldErrors: {},
      message: 'Your session may have expired. Please sign in again.',
    };
  }

  if (error.status === 403) {
    return {
      fieldErrors: {},
      message: 'You do not have permission to manage Products.',
    };
  }

  if (error.status === 404) {
    return {
      fieldErrors: {},
      message: 'This Product or Category is no longer available.',
    };
  }

  if (error.status === 409) {
    return {
      fieldErrors: {},
      message:
        mode.type === 'create'
          ? 'A Product already uses this SKU. Enter a different SKU.'
          : 'The Product could not be saved because of a conflict. Review the Category and try again.',
    };
  }

  if (error.status === 422) {
    const errors = error.details?.errors ?? {};
    const fieldErrors: FieldErrors = {};
    const fields: ProductField[] = [
      'name',
      'sku',
      'category_id',
      'description',
      'image_reference',
    ];
    for (const field of fields) {
      const message = errors[field]?.[0];
      if (message) {
        fieldErrors[field] = message;
      }
    }

    return {
      fieldErrors,
      message:
        Object.keys(fieldErrors).length > 0
          ? ''
          : 'Please review the Product details and try again.',
    };
  }

  return {
    fieldErrors: {},
    message: 'The Product could not be saved. Check your connection and try again.',
  };
}

function validateValues(
  values: FormValues,
  mode: ProductFormMode,
): FieldErrors {
  const errors: FieldErrors = {};
  const name = values.name.trim();
  const description = values.description.trim();
  const imageReference = values.imageReference.trim();

  if (!name) {
    errors.name = 'Product name is required.';
  } else if (Array.from(name).length > 255) {
    errors.name = 'Product name must be 255 characters or fewer.';
  }

  if (!values.categoryId) {
    errors.category_id = 'Select a Category.';
  }

  if (mode.type === 'create') {
    const sku = values.sku.trim();
    if (!sku) {
      errors.sku = 'SKU is required.';
    } else if (sku.length > 64) {
      errors.sku = 'SKU must be 64 characters or fewer.';
    } else if ([...sku].some((character) => character.charCodeAt(0) > 0x7f)) {
      errors.sku = 'SKU must contain ASCII characters only.';
    }
  }

  if (Array.from(description).length > 65535) {
    errors.description = 'Description must be 65,535 characters or fewer.';
  }

  if (Array.from(imageReference).length > 512) {
    errors.image_reference = 'Image Reference must be 512 characters or fewer.';
  }

  return errors;
}

function fieldProps(
  field: ProductField,
  errors: FieldErrors,
): { 'aria-invalid': boolean; 'aria-describedby'?: string } {
  const message = errors[field];
  return {
    'aria-invalid': Boolean(message),
    'aria-describedby': message ? `product-${field}-error` : undefined,
  };
}

function getImageActionErrorMessage(
  error: unknown,
  action: 'upload' | 'delete',
): string {
  if (error instanceof ApiError) {
    if (error.status === 401) {
      return 'Your session may have expired. Please sign in again.';
    }
    if (error.status === 403) {
      return 'You do not have permission to manage Product images.';
    }
    if (error.status === 404) {
      return 'This Product is no longer available.';
    }
    if (error.status === 413 || error.code === 'PAYLOAD_TOO_LARGE') {
      return 'The uploaded image is too large. Maximum allowed size is 2 MB.';
    }
    if (error.status === 422) {
      const imageError = error.details?.errors?.image?.[0];
      if (imageError) {
        return imageError;
      }
      return 'The uploaded image did not pass validation. Use a JPEG, PNG, or WebP file (1x1 to 4096x4096, max 2 MB).';
    }
  }

  return action === 'upload'
    ? 'The Product image could not be uploaded. Check your connection and try again.'
    : 'The Product image could not be deleted. Check your connection and try again.';
}

function ProductFormPage({ mode }: { mode: ProductFormMode }) {
  const { user } = useAuth();
  const canManageProducts = hasAnyEffectiveRole(
    user?.roles,
    PRODUCT_ROUTE_ROLES.manage,
  );
  const navigate = useNavigate();
  const mounted = useMountedRef();
  const [loadAttempt, setLoadAttempt] = useState(0);
  const [loadState, setLoadState] = useState<FormLoadState>({
    status: 'loading',
  });
  const [values, setValues] = useState<FormValues>(initialValues);
  const [fieldErrors, setFieldErrors] = useState<FieldErrors>({});
  const [formError, setFormError] = useState('');
  const [isSubmitting, setIsSubmitting] = useState(false);
  const submitLock = useRef(false);
  const loadRequestRef = useRef<FormLoadRequest | null>(null);

  // Dedicated image management state (Edit mode only, Admin/Manager only)
  const fileInputRef = useRef<HTMLInputElement | null>(null);
  const imageActionLock = useRef(false);
  const [selectedFile, setSelectedFile] = useState<File | null>(null);
  const [previewUrl, setPreviewUrl] = useState<string | null>(null);
  const [isValidatingFile, setIsValidatingFile] = useState(false);
  const [isUploadingImage, setIsUploadingImage] = useState(false);
  const [isDeletingImage, setIsDeletingImage] = useState(false);
  const [confirmDeleteImage, setConfirmDeleteImage] = useState(false);
  const [imageFeedback, setImageFeedback] = useState<{
    type: 'success' | 'error';
    message: string;
  } | null>(null);

  useEffect(() => {
    return () => {
      if (previewUrl && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
        URL.revokeObjectURL(previewUrl);
      }
    };
  }, [previewUrl]);

  const clearSelectedFile = () => {
    setSelectedFile(null);
    setPreviewUrl((current) => {
      if (current && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
        URL.revokeObjectURL(current);
      }
      return null;
    });
    if (fileInputRef.current) {
      fileInputRef.current.value = '';
    }
  };

  const handleImageFileChange = async (event: ChangeEvent<HTMLInputElement>) => {
    const file = event.target.files?.[0] ?? null;
    setImageFeedback(null);
    setConfirmDeleteImage(false);

    if (!file) {
      clearSelectedFile();
      return;
    }

    setIsValidatingFile(true);
    const validationError = await validateProductImageFile(file);
    if (!mounted.current) {
      return;
    }
    setIsValidatingFile(false);

    if (validationError) {
      clearSelectedFile();
      setImageFeedback({ type: 'error', message: validationError });
      return;
    }

    setSelectedFile(file);
    setPreviewUrl((current) => {
      if (current && typeof URL !== 'undefined' && typeof URL.revokeObjectURL === 'function') {
        URL.revokeObjectURL(current);
      }
      if (typeof URL !== 'undefined' && typeof URL.createObjectURL === 'function') {
        return URL.createObjectURL(file);
      }
      return null;
    });
  };

  const handleImageUpload = async () => {
    if (
      mode.type !== 'edit' ||
      !canManageProducts ||
      !selectedFile ||
      imageActionLock.current ||
      submitLock.current
    ) {
      return;
    }

    const hadImage = Boolean(
      loadState.status === 'ready' && loadState.product?.image_reference,
    );

    imageActionLock.current = true;
    setIsUploadingImage(true);
    setConfirmDeleteImage(false);
    setImageFeedback(null);

    try {
      const uploadResponse = await uploadProductImage(mode.productId, selectedFile);
      let refreshedProduct: Product = uploadResponse.data;

      try {
        const latest = await getProduct(mode.productId);
        refreshedProduct = latest.data;
      } catch {
        // Fall back to the authoritative ProductResource returned by the upload endpoint.
      }

      if (!mounted.current) {
        return;
      }

      setLoadState((current) =>
        current.status === 'ready'
          ? { ...current, product: refreshedProduct }
          : current,
      );
      setValues((current) => ({
        ...current,
        imageReference: refreshedProduct.image_reference ?? '',
      }));
      clearSelectedFile();
      setImageFeedback({
        type: 'success',
        message: hadImage
          ? 'Product image replaced successfully.'
          : 'Product image uploaded successfully.',
      });
    } catch (error) {
      if (mounted.current) {
        setImageFeedback({
          type: 'error',
          message: getImageActionErrorMessage(error, 'upload'),
        });
      }
    } finally {
      imageActionLock.current = false;
      if (mounted.current) {
        setIsUploadingImage(false);
      }
    }
  };

  const handleImageDelete = async () => {
    if (
      mode.type !== 'edit' ||
      !canManageProducts ||
      imageActionLock.current ||
      submitLock.current
    ) {
      return;
    }

    imageActionLock.current = true;
    setIsDeletingImage(true);
    setImageFeedback(null);

    try {
      const deleteResponse = await deleteProductImage(mode.productId);
      let refreshedProduct: Product = deleteResponse.data;

      try {
        const latest = await getProduct(mode.productId);
        refreshedProduct = latest.data;
      } catch {
        // Fall back to the authoritative ProductResource returned by the delete endpoint.
      }

      if (!mounted.current) {
        return;
      }

      setLoadState((current) =>
        current.status === 'ready'
          ? { ...current, product: refreshedProduct }
          : current,
      );
      setValues((current) => ({
        ...current,
        imageReference: refreshedProduct.image_reference ?? '',
      }));
      clearSelectedFile();
      setConfirmDeleteImage(false);
      setImageFeedback({
        type: 'success',
        message: 'Product image removed successfully.',
      });
    } catch (error) {
      if (mounted.current) {
        setConfirmDeleteImage(false);
        setImageFeedback({
          type: 'error',
          message: getImageActionErrorMessage(error, 'delete'),
        });
      }
    } finally {
      imageActionLock.current = false;
      if (mounted.current) {
        setIsDeletingImage(false);
      }
    }
  };

  useEffect(() => {
    let active = true;
    const productId = mode.type === 'edit' ? mode.productId : '';
    const requestKey = `${mode.type}:${productId}:${loadAttempt}`;
    let request = loadRequestRef.current;
    if (!request || request.key !== requestKey) {
      request = { key: requestKey, promise: loadFormData(mode) };
      loadRequestRef.current = request;
    }

    void request.promise.then(
      (data) => {
        if (loadRequestRef.current === request) {
          loadRequestRef.current = null;
        }
        if (!active) {
          return;
        }

        if (data.product) {
          setValues({
            name: data.product.name,
            sku: 'sku' in data.product ? data.product.sku : '',
            categoryId: String(data.product.category.id),
            description: data.product.description ?? '',
            imageReference: data.product.image_reference ?? '',
          });
        }
        setLoadState({ status: 'ready', ...data });
      },
      (error: unknown) => {
        if (loadRequestRef.current === request) {
          loadRequestRef.current = null;
        }
        if (active) {
          setLoadState({
            status: 'error',
            message: getLoadErrorMessage(error, mode),
          });
        }
      },
    );

    return () => {
      active = false;
    };
  }, [loadAttempt, mode]);

  const handleSubmit = async (event: FormEvent<HTMLFormElement>) => {
    event.preventDefault();
    if (
      submitLock.current ||
      imageActionLock.current ||
      loadState.status !== 'ready'
    ) {
      return;
    }

    const errors = validateValues(values, mode);
    setFieldErrors(errors);
    setFormError('');
    if (Object.keys(errors).length > 0) {
      return;
    }

    const categoryId = Number(values.categoryId);
    const activeCategories = loadState.categories.filter(
      (category) => category.is_active === true,
    );
    const currentCategoryId = loadState.product
      ? String(loadState.product.category.id)
      : null;
    const isCurrentCategory =
      mode.type === 'edit' && values.categoryId === currentCategoryId;
    if (
      (!activeCategories.some(
        (category) => String(category.id) === values.categoryId,
      ) &&
        !isCurrentCategory) ||
      (mode.type === 'create' && activeCategories.length === 0)
    ) {
      setFieldErrors({ category_id: 'Select an Active Category.' });
      return;
    }

    const description = values.description.trim() || null;
    const imageReference = values.imageReference.trim() || null;
    submitLock.current = true;
    setIsSubmitting(true);

    try {
      if (mode.type === 'create') {
        const payload: ProductCreatePayload = {
          name: values.name.trim(),
          sku: values.sku.trim(),
          category_id: categoryId,
          description,
          image_reference: imageReference,
        };
        await createProduct(payload);
      } else {
        const payload: ProductUpdatePayload = {
          name: values.name.trim(),
          category_id: categoryId,
          description,
          image_reference: imageReference,
        };
        await updateProduct(mode.productId, payload);
      }

      if (mounted.current) {
        navigate('/products', {
          state: {
            productFeedback:
              mode.type === 'create'
                ? 'Product created successfully.'
                : 'Product updated successfully.',
          },
        });
      }
    } catch (error) {
      if (mounted.current) {
        const result = getSaveError(error, mode);
        setFieldErrors(result.fieldErrors);
        setFormError(result.message);
      }
    } finally {
      submitLock.current = false;
      if (mounted.current) {
        setIsSubmitting(false);
      }
    }
  };

  const isEdit = mode.type === 'edit';
  const title = isEdit ? 'Edit Product' : 'Create Product';
  const activeCategories =
    loadState.status === 'ready'
      ? loadState.categories.filter((category) => category.is_active === true)
      : [];
  const currentCategory =
    loadState.status === 'ready' ? loadState.product?.category : undefined;
  const categoryOptions =
    loadState.status === 'ready'
      ? loadState.categories.filter(
          (category) =>
            category.is_active === true ||
            (isEdit &&
              currentCategory !== undefined &&
              String(category.id) === String(currentCategory.id)),
        )
      : [];

  if (
    loadState.status === 'ready' &&
    isEdit &&
    currentCategory &&
    !categoryOptions.some(
      (category) => String(category.id) === String(currentCategory.id),
    )
  ) {
    categoryOptions.push({
      id: currentCategory.id,
      name: currentCategory.name,
    });
  }

  const isImageBusy = isValidatingFile || isUploadingImage || isDeletingImage;
  const canSubmit =
    loadState.status === 'ready' &&
    !isSubmitting &&
    !isImageBusy &&
    (isEdit
      ? categoryOptions.length > 0
      : activeCategories.length > 0);

  return (
    <section className="page product-form-page" aria-labelledby="product-form-heading">
      <div className="page-heading">
        <p className="eyebrow">Product management</p>
        <h2 id="product-form-heading">{title}</h2>
        <p className="page-description">
          {isEdit
            ? 'Update Product information. SKU cannot be changed.'
            : 'Add a Product to the catalogue.'}
        </p>
      </div>

      {loadState.status === 'loading' && (
        <p className="product-state" role="status">
          {isEdit ? 'Loading Product and Categories...' : 'Loading Categories...'}
        </p>
      )}

      {loadState.status === 'error' && (
        <div className="product-state product-state--error" role="alert">
          <p>{loadState.message}</p>
          <button
            className="button button--secondary"
            type="button"
            onClick={() => {
              setLoadState({ status: 'loading' });
              setLoadAttempt((attempt) => attempt + 1);
            }}
          >
            Retry
          </button>
        </div>
      )}

      {loadState.status === 'ready' && (
        <>
          {activeCategories.length === 0 && (
            <p className="product-state" role="status">
              {isEdit && currentCategory
                ? 'No other Active Categories are available. You can keep the Product in its current Category.'
                : 'No Active Categories are available. Create or reactivate a Category before creating a Product.'}
            </p>
          )}

          <form
            className="product-form"
            aria-labelledby="product-form-heading"
            noValidate
            onSubmit={(event) => void handleSubmit(event)}
          >
            {formError && (
              <p className="form-message form-message--error" role="alert">
                {formError}
              </p>
            )}

            <div className="form-field">
              <label htmlFor="product-name">Product name (required)</label>
              <input
                id="product-name"
                name="name"
                type="text"
                required
                maxLength={255}
                value={values.name}
                {...fieldProps('name', fieldErrors)}
                onChange={(event) => {
                  setValues((current) => ({ ...current, name: event.target.value }));
                  setFieldErrors((current) => ({ ...current, name: undefined }));
                  setFormError('');
                }}
              />
              {fieldErrors.name && (
                <p className="field-message" id="product-name-error" role="alert">
                  {fieldErrors.name}
                </p>
              )}
            </div>

            {isEdit ? (
              <div className="form-field">
                <span>SKU (read-only)</span>
                <p className="product-form__readonly">
                  {loadState.product && 'sku' in loadState.product
                    ? loadState.product.sku
                    : 'Unavailable'}
                </p>
                <p className="product-form__hint">
                  SKU is immutable and is not included in the update request.
                </p>
              </div>
            ) : (
              <div className="form-field">
                <label htmlFor="product-sku">SKU (required)</label>
                <input
                  id="product-sku"
                  name="sku"
                  type="text"
                  required
                  maxLength={64}
                  value={values.sku}
                  {...fieldProps('sku', fieldErrors)}
                  onChange={(event) => {
                    setValues((current) => ({ ...current, sku: event.target.value }));
                    setFieldErrors((current) => ({ ...current, sku: undefined }));
                    setFormError('');
                  }}
                />
                {fieldErrors.sku && (
                  <p className="field-message" id="product-sku-error" role="alert">
                    {fieldErrors.sku}
                  </p>
                )}
              </div>
            )}

            <div className="form-field">
              <label htmlFor="product-category">Category (required)</label>
              <select
                id="product-category"
                name="category_id"
                required
                value={values.categoryId}
                {...fieldProps('category_id', fieldErrors)}
                onChange={(event) => {
                  setValues((current) => ({
                    ...current,
                    categoryId: event.target.value,
                  }));
                  setFieldErrors((current) => ({
                    ...current,
                    category_id: undefined,
                  }));
                  setFormError('');
                }}
              >
                <option value="">Select a Category</option>
                {categoryOptions.map((category) => {
                  const isCurrent =
                    isEdit &&
                    currentCategory !== undefined &&
                    String(category.id) === String(currentCategory.id);
                  const categoryName =
                    category.is_active === false
                      ? `${category.name} (current, archived)`
                      : category.is_active === true
                        ? category.name
                        : `${category.name} (current Category)`;

                  return (
                    <option key={category.id} value={category.id}>
                      {isCurrent ? categoryName : category.name}
                    </option>
                  );
                })}
              </select>
              {fieldErrors.category_id && (
                <p
                  className="field-message"
                  id="product-category_id-error"
                  role="alert"
                >
                  {fieldErrors.category_id}
                </p>
              )}
            </div>

            <div className="form-field">
              <label htmlFor="product-description">Description</label>
              <textarea
                id="product-description"
                name="description"
                maxLength={65535}
                rows={4}
                value={values.description}
                {...fieldProps('description', fieldErrors)}
                onChange={(event) => {
                  setValues((current) => ({
                    ...current,
                    description: event.target.value,
                  }));
                  setFieldErrors((current) => ({
                    ...current,
                    description: undefined,
                  }));
                  setFormError('');
                }}
              />
              {fieldErrors.description && (
                <p
                  className="field-message"
                  id="product-description-error"
                  role="alert"
                >
                  {fieldErrors.description}
                </p>
              )}
            </div>

            {!isEdit && (
              <div className="form-field">
                <label htmlFor="product-image-reference">Image Reference</label>
                <input
                  id="product-image-reference"
                  name="image_reference"
                  type="text"
                  maxLength={512}
                  value={values.imageReference}
                  aria-describedby={
                    fieldErrors.image_reference
                      ? 'product-image_reference-error product-image-reference-help'
                      : 'product-image-reference-help'
                  }
                  aria-invalid={Boolean(fieldErrors.image_reference)}
                  onChange={(event) => {
                    setValues((current) => ({
                      ...current,
                      imageReference: event.target.value,
                    }));
                    setFieldErrors((current) => ({
                      ...current,
                      image_reference: undefined,
                    }));
                    setFormError('');
                  }}
                />
                <p className="product-form__hint" id="product-image-reference-help">
                  Optional legacy relative storage reference. Save the Product
                  first to upload a managed image from the Edit page.
                </p>
                {fieldErrors.image_reference && (
                  <p
                    className="field-message"
                    id="product-image_reference-error"
                    role="alert"
                  >
                    {fieldErrors.image_reference}
                  </p>
                )}
              </div>
            )}

            <div className="product-form__actions">
              <button
                className="button button--primary"
                type="submit"
                disabled={!canSubmit}
              >
                {isSubmitting
                  ? 'Saving...'
                  : isEdit
                    ? 'Save Changes'
                    : 'Create Product'}
              </button>
              <Link className="button button--secondary" to="/products">
                Cancel
              </Link>
            </div>
          </form>

          {isEdit && canManageProducts && loadState.product && (
            <section
              className="panel-card product-image-manager"
              aria-labelledby="product-image-heading"
            >
              <div className="page-heading">
                <h3 id="product-image-heading">Product Image</h3>
                <p className="page-description">
                  Upload a JPEG, PNG, or WebP image (1×1 to 4096×4096 pixels,
                  max 2 MB). Changes apply independently from Product metadata
                  edits.
                </p>
              </div>

              {imageFeedback && (
                <p
                  className={
                    imageFeedback.type === 'error'
                      ? 'form-message form-message--error'
                      : 'category-feedback'
                  }
                  role={imageFeedback.type === 'error' ? 'alert' : 'status'}
                >
                  {imageFeedback.message}
                </p>
              )}

              <div className="product-image-manager__grid">
                <div className="product-image-manager__slot">
                  <p className="status-label">Current Image</p>
                  <ProductImage
                    productId={mode.productId}
                    productName={loadState.product.name}
                    imageReference={loadState.product.image_reference}
                    className="product-card__image product-image-manager__preview"
                  />
                  {loadState.product.image_reference &&
                    !isManagedProductImageKey(
                      loadState.product.image_reference,
                    ) && (
                      <p className="product-form__hint">
                        This Product currently has a legacy non-managed image
                        reference. Upload a new image to replace it, or remove it.
                      </p>
                    )}
                </div>

                {selectedFile && (
                  <div className="product-image-manager__slot">
                    <p className="status-label">Selected Preview</p>
                    <div className="product-card__image product-image-manager__preview">
                      {previewUrl ? (
                        <img
                          src={previewUrl}
                          alt={`Selected preview for ${loadState.product.name}`}
                        />
                      ) : (
                        <span>{selectedFile.name}</span>
                      )}
                    </div>
                    <p className="product-form__hint">{selectedFile.name}</p>
                  </div>
                )}
              </div>

              <div className="form-field">
                <label htmlFor="product-image-file">
                  {loadState.product.image_reference
                    ? 'Replace Product Image'
                    : 'Upload Product Image'}
                </label>
                <input
                  ref={fileInputRef}
                  id="product-image-file"
                  name="image"
                  type="file"
                  accept="image/jpeg,image/png,image/webp"
                  disabled={isSubmitting || isImageBusy}
                  onChange={(event) => void handleImageFileChange(event)}
                />
              </div>

              {isValidatingFile && (
                <p className="product-state" role="status">
                  Validating selected image...
                </p>
              )}

              {confirmDeleteImage && (
                <div className="category-confirmation">
                  <p>Remove the current image from this Product?</p>
                  <div className="category-row-actions">
                    <button
                      className="button button--primary"
                      type="button"
                      disabled={isSubmitting || isImageBusy}
                      onClick={() => void handleImageDelete()}
                    >
                      {isDeletingImage ? 'Removing...' : 'Confirm Remove Image'}
                    </button>
                    <button
                      className="button button--secondary"
                      type="button"
                      disabled={isDeletingImage}
                      onClick={() => setConfirmDeleteImage(false)}
                    >
                      Cancel
                    </button>
                  </div>
                </div>
              )}

              <div className="category-row-actions">
                <button
                  className="button button--primary"
                  type="button"
                  disabled={!selectedFile || isSubmitting || isImageBusy}
                  onClick={() => void handleImageUpload()}
                >
                  {isUploadingImage
                    ? 'Uploading...'
                    : loadState.product.image_reference
                      ? 'Replace Image'
                      : 'Upload Image'}
                </button>
                {selectedFile && (
                  <button
                    className="button button--secondary"
                    type="button"
                    disabled={isUploadingImage || isDeletingImage}
                    onClick={() => {
                      clearSelectedFile();
                      setImageFeedback(null);
                    }}
                  >
                    Clear Selection
                  </button>
                )}
                {loadState.product.image_reference && !confirmDeleteImage && (
                  <button
                    className="button button--secondary"
                    type="button"
                    disabled={isSubmitting || isImageBusy}
                    onClick={() => {
                      setImageFeedback(null);
                      setConfirmDeleteImage(true);
                    }}
                  >
                    Delete Image
                  </button>
                )}
              </div>
            </section>
          )}
        </>
      )}
    </section>
  );
}

export function ProductCreatePage() {
  return <ProductFormPage mode={{ type: 'create' }} />;
}

export function ProductEditPage() {
  const { productId } = useParams();
  if (!productId) {
    return <Navigate to="/products" replace />;
  }

  return (
    <ProductFormPage
      key={productId}
      mode={{ type: 'edit', productId }}
    />
  );
}
