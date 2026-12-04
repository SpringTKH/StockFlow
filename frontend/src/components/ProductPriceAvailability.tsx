import type { Product } from '../services/api/productTypes';

type Props = {
  product: Product;
  customerCurrency: string | null;
  canViewProductPrices: boolean;
  canManageProducts: boolean;
};

function ProductPriceAvailability({
  product,
  customerCurrency,
  canViewProductPrices,
  canManageProducts,
}: Props) {
  return (
    <>
      {customerCurrency !== null && 'selling_price' in product &&
        product.selling_price.currency_code === customerCurrency && (
        <p className="product-card__detail">
          <span>Selling price</span>
          <strong>
            {product.selling_price.currency_code}{' '}
            {product.selling_price.selling_price}
          </strong>
        </p>
      )}
      {customerCurrency !== null && 'selling_price' in product &&
        product.selling_price.currency_code !== customerCurrency && (
        <p className="product-confirmation__error" role="alert">
          Price unavailable. Refresh the page and try again.
        </p>
      )}
      {canViewProductPrices && 'selling_prices' in product &&
        product.selling_prices.map((price) => (
          <div className="product-card__price" key={price.currency_code}>
            <p className="product-card__detail">
              <span>{price.currency_code} selling price</span>
              <strong>{price.selling_price}</strong>
            </p>
            {canManageProducts && 'cost_price' in price && (
              <p className="product-card__detail">
                <span>{price.currency_code} cost price</span>
                <strong>{price.cost_price}</strong>
              </p>
            )}
          </div>
        ))}
      {customerCurrency !== null && 'availability_status' in product && (
        <p
          className={`product-availability product-availability--${product.availability_status.toLowerCase().replace('_', '-')}`}
        >
          {product.availability_status === 'IN_STOCK' ? 'In stock' : 'Out of stock'}
        </p>
      )}
    </>
  );
}

export default ProductPriceAvailability;
