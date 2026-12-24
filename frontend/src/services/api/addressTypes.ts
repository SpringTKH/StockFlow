import type { SupportedCountry } from './authTypes';

export type SavedAddress = {
  id: string;
  recipient_full_name: string;
  contact_phone_number: string;
  address_line_1: string;
  address_line_2: string | null;
  city_or_town: string;
  state_or_province: string;
  postal_code: string;
  country: SupportedCountry;
  is_default: boolean;
  created_at: string | null;
  updated_at: string | null;
};

export type SavedAddressPayload = {
  recipient_full_name: string;
  contact_phone_number: string;
  address_line_1: string;
  address_line_2: string | null;
  city_or_town: string;
  state_or_province: string;
  postal_code: string;
  country: SupportedCountry;
};

export type SavedAddressListResponse = {
  data: SavedAddress[];
};

export type SavedAddressResponse = {
  data: SavedAddress;
};
