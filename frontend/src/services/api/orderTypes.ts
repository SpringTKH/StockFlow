import type { PaginationMeta } from './inventoryTypes';

export type OrderStatus = 'Pending' | 'Processing' | 'Completed' | 'Cancelled';
export type OrderPaymentStatus = 'Unpaid' | 'Pending' | 'Paid' | 'Failed';
export type OrderTargetStatus = 'Processing' | 'Completed';

export type OrderItemSummary = {
  id: string;
  product_id: string;
  product_name_snapshot: string;
  sku_snapshot?: string;
  quantity: number;
  unit_price_snapshot: string;
  currency_code: string;
};

export type OrderAddressSnapshot = {
  recipient_full_name: string;
  contact_phone_number: string;
  address_line_1: string;
  address_line_2: string | null;
  city_or_town: string;
  state_or_province: string;
  postal_code: string;
  country: string;
};

export type OrderSummary = {
  id: string;
  customer_id?: string;
  cancelled_by?: string | null;
  order_status: OrderStatus;
  payment_status: OrderPaymentStatus;
  order_currency: string;
  subtotal: string;
  shipping_fee_snapshot: string;
  total: string;
  cancellation_reason: string | null;
  created_at: string;
  updated_at: string;
};

export type OrderDetail = OrderSummary & {
  items?: OrderItemSummary[];
  shipping_address?: OrderAddressSnapshot | null;
};

export type OrderListResponse = {
  data: OrderSummary[];
  meta: PaginationMeta;
};

export type OrderDetailResponse = {
  data: OrderDetail;
};

export type StaffOrderFulfilment = {
  order_id: string;
  order_status: OrderStatus;
  shipping_address: OrderAddressSnapshot | null;
  items: OrderItemSummary[];
};

export type StaffOrderFulfilmentResponse = {
  data: StaffOrderFulfilment;
};

export type CheckoutRequestPayload = {
  idempotency_key: string;
  shipping_address_id?: string | null;
  price_versions: Record<string, number>;
};

export type ChangedPriceItem = {
  product_id: string;
  currency_code: string;
  current_price_version: number;
  current_selling_price: string;
  expected_price_version: number;
};
