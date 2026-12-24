import { apiClient } from './apiClient';
import type {
  CurrentUserResponse,
  LoginRequest,
  LoginResponse,
  LogoutResponse,
  RegisterRequest,
  RegisterResponse,
  UpdateAccountCountryRequest,
  UpdateAccountCountryResponse,
} from './authTypes';

export const authService = {
  login(email: string, password: string): Promise<LoginResponse> {
    const body: LoginRequest = { email, password };
    return apiClient.post<LoginResponse>('/login', body);
  },

  register(payload: RegisterRequest): Promise<RegisterResponse> {
    return apiClient.post<RegisterResponse>('/register', payload);
  },

  logout(): Promise<LogoutResponse> {
    return apiClient.post<LogoutResponse>('/logout');
  },

  getCurrentUser(): Promise<CurrentUserResponse> {
    return apiClient.get<CurrentUserResponse>('/me');
  },

  updateAccountCountry(
    payload: UpdateAccountCountryRequest,
  ): Promise<UpdateAccountCountryResponse> {
    return apiClient.patch<UpdateAccountCountryResponse>(
      '/me/account-country',
      payload,
    );
  },
};
