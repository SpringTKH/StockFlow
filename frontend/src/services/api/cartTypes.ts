export type CartIneligibilityReason =
  | 'PRODUCT_ARCHIVED'
  | 'CATEGORY_ARCHIVED'
  | 'PRICE_UNAVAILABLE'
  | 'OUT_OF_STOCK';

export type CartItemView = {
  id: string;
  product_id: string;
  quantity: number;
  product: {
    id: string;
    name: string;
    image_reference: string | null;
    is_active: boolean;
    category_is_active: boolean;
  };
  current_unit_price: string | null;
  currency_code: string | null;
  price_version: number | null;
  availability_status: 'IN_STOCK' | 'OUT_OF_STOCK';
  is_checkout_eligible: boolean;
  reason: CartIneligibilityReason | null;
};

export type CartView = {
  id: string | null;
  currency_code: string | null;
  items: CartItemView[];
};

export type CartResponse = {
  data: CartView;
};
