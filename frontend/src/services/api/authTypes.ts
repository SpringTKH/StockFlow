export const SUPPORTED_COUNTRIES = ['MY', 'SG', 'US'] as const;

export type SupportedCountry = (typeof SUPPORTED_COUNTRIES)[number];

export type AuthUser = {
  id: number | string;
  name: string;
  email: string;
  account_country: string | null;
  default_currency: string | null;
  roles: string[];
};

export type LoginRequest = {
  email: string;
  password: string;
};

export type LoginResponse = {
  message: string;
  data: AuthUser;
};

export type RegisterRequest = {
  name: string;
  email: string;
  password: string;
  country: SupportedCountry;
};

export type RegisterResponse = {
  message: string;
  data: AuthUser;
};

export type UpdateAccountCountryRequest = {
  account_country: SupportedCountry;
  default_address_id?: string | null;
};

export type UpdateAccountCountryResponse = {
  data: AuthUser & {
    default_address: {
      id: string;
      country: string;
      is_default: boolean;
    } | null;
    cart_cleared: boolean;
  };
};

export type CurrentUserResponse = {
  data: AuthUser;
};

export type LogoutResponse = {
  message: string;
};
