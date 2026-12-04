export type ProductId = string;

export type ProductAvailabilityStatus = 'IN_STOCK' | 'OUT_OF_STOCK';

export type ProductCategory = {
  id: number;
  name: string;
};

export type ProductBase = {
  id: ProductId;
  name: string;
  description: string | null;
  category: ProductCategory;
  image_reference: string | null;
};

export type CustomerSellingPrice = {
  currency_code: string;
  selling_price: string;
  price_version: number;
};

export type ProductPriceCurrency = 'MYR' | 'SGD' | 'USD';

export type ProductPrice = Omit<CustomerSellingPrice, 'currency_code'> & {
  currency_code: ProductPriceCurrency;
  cost_price?: string;
};

export type ProductPriceCollectionResponse = {
  data: ProductPrice[];
};

export type ProductPriceResponse = {
  data: ProductPrice;
};

export type ProductPriceMutationResponse = {
  data: ProductPrice & { cost_price: string };
};

export type ProductPriceUpdatePayload = {
  selling_price: string;
  cost_price: string;
};

export type PublicProduct = ProductBase;

export type CustomerProduct = ProductBase & {
  selling_price: CustomerSellingPrice;
  availability_status: ProductAvailabilityStatus;
};

export type StaffViewerProduct = ProductBase & {
  sku: string;
  selling_prices: CustomerSellingPrice[];
  is_active: boolean;
};

export type AdminManagerProduct = ProductBase & {
  sku: string;
  selling_prices: Array<CustomerSellingPrice & { cost_price: string }>;
  is_active: boolean;
};

export type Product =
  | PublicProduct
  | CustomerProduct
  | StaffViewerProduct
  | AdminManagerProduct;

export type ProductListQuery = {
  page?: number;
  per_page?: number;
};

export type ProductPaginationMeta = {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
};

export type ProductListResponse<TProduct extends Product = Product> = {
  data: TProduct[];
  meta: ProductPaginationMeta;
};

export type ProductResponse<TProduct extends Product = Product> = {
  data: TProduct;
};

export type ProductCreatePayload = {
  name: string;
  sku: string;
  category_id: number;
  description?: string | null;
  image_reference?: string | null;
};

export type ProductUpdatePayload = {
  name: string;
  category_id: number;
  description: string | null;
  image_reference: string | null;
};

export type ProductLifecycleResponse = ProductResponse<AdminManagerProduct>;
