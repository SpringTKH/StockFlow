export type PaginationMeta = {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
};

export type InventoryProductSummary = {
  id: string;
  name: string;
  sku: string;
  is_active: boolean;
};

export type InventoryRecord = {
  id: string;
  product_id: string;
  product: InventoryProductSummary;
  current_stock: number;
};

export type InventoryListResponse = {
  data: InventoryRecord[];
  meta: PaginationMeta;
};

export type InventoryDetailResponse = {
  data: InventoryRecord;
};

export type InventoryTransactionType =
  | 'Stock In'
  | 'Stock Out'
  | 'Stock Adjustment'
  | 'Sales Deduction'
  | 'Cancellation Restoration';

export type MovementDirection = 'IN' | 'OUT';

export type InventoryTransactionRecord = {
  id: string;
  inventory_id: string;
  product_id: string;
  product: InventoryProductSummary;
  reference_number: string;
  transaction_type: InventoryTransactionType;
  movement_direction: MovementDirection;
  quantity: number;
  reason: string | null;
  performed_by: {
    id: string;
    name: string;
  } | null;
  order_id: string | null;
  reversal_of_transaction_id: string | null;
  restores_transaction_id: string | null;
  created_at: string;
};

export type InventoryTransactionListResponse = {
  data: InventoryTransactionRecord[];
  meta: PaginationMeta;
};

export type InventoryTransactionFilters = {
  product_id?: string;
  transaction_type?: InventoryTransactionType | '';
  movement_direction?: MovementDirection | '';
  reference_number?: string;
  date_from?: string;
  date_to?: string;
  page?: number;
  per_page?: number;
};

export type StockOperationRequest = {
  quantity: number;
  reason: string;
  idempotency_key: string;
};

export type StockOperationResponse = {
  data: {
    inventory: InventoryRecord;
    transaction: InventoryTransactionRecord;
  };
};

export type ReverseTransactionRequest = {
  reason: string;
  idempotency_key: string;
};

export type ReverseTransactionResponse = {
  data: InventoryTransactionRecord;
};
