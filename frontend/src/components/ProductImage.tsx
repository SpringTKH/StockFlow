import { useState } from 'react';
import { getBackendOrigin } from '../services/api/apiConfig';
import {
  getProductImageUrl,
  isManagedProductImageKey,
} from '../services/api/productService';

export type ProductImageProps = {
  productId: string | null;
  productName: string;
  imageReference: string | null | undefined;
  className?: string;
};

function needsCrossOriginCredentials(): boolean {
  let backendOrigin = '';
  try {
    backendOrigin = getBackendOrigin();
  } catch {
    return false;
  }

  if (!backendOrigin) {
    return false;
  }

  if (typeof window === 'undefined' || !window.location?.origin) {
    return true;
  }

  return backendOrigin !== window.location.origin;
}

function ProductImage({
  productId,
  productName,
  imageReference,
  className = 'product-card__image',
}: ProductImageProps) {
  const [failedRenderKey, setFailedRenderKey] = useState<string | null>(null);

  const canDisplayManagedImage =
    productId !== null && isManagedProductImageKey(imageReference);
  const renderKey = canDisplayManagedImage
    ? `${productId}:${imageReference}`
    : null;

  if (!canDisplayManagedImage || renderKey === null || failedRenderKey === renderKey) {
    return (
      <div className={className} aria-hidden="true">
        Image preview unavailable
      </div>
    );
  }

  const imageUrl = getProductImageUrl(productId, imageReference);
  const crossOrigin = needsCrossOriginCredentials()
    ? 'use-credentials'
    : undefined;

  return (
    <div className={className}>
      <img
        src={imageUrl}
        alt={productName}
        crossOrigin={crossOrigin}
        loading="lazy"
        onError={() => setFailedRenderKey(renderKey)}
      />
    </div>
  );
}

export default ProductImage;
