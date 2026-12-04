export type AuthUser = {
  id: number;
  name: string;
  email: string;
  account_country: string;
  default_currency: string;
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

export type CurrentUserResponse = {
  data: AuthUser;
};

export type LogoutResponse = {
  message: string;
};
