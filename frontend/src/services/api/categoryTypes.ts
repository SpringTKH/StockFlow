export type Category = {
  id: number;
  name: string;
  is_active?: boolean;
};

export type CategoryInput = {
  name: string;
};

export type CategoryListResponse = {
  data: Category[];
};

export type CategoryResponse = {
  data: Category;
};
