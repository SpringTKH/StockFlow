import { apiClient } from './apiClient';
import type {
  CurrentUserResponse,
  LoginRequest,
  LoginResponse,
  LogoutResponse,
} from './authTypes';

export const authService = {
  login(email: string, password: string): Promise<LoginResponse> {
    const body: LoginRequest = { email, password };
    return apiClient.post<LoginResponse>('/login', body);
  },

  logout(): Promise<LogoutResponse> {
    return apiClient.post<LogoutResponse>('/logout');
  },

  getCurrentUser(): Promise<CurrentUserResponse> {
    return apiClient.get<CurrentUserResponse>('/me');
  },
};
