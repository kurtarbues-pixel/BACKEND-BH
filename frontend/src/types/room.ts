export type RoomStatus = 'available' | 'reserved' | 'occupied' | 'maintenance';

export interface RoomImage {
  id: number;
  room_id: number;
  url: string;
  is_primary?: boolean;
}

export interface Room {
  id: number;
  room_number: string;
  title: string;
  type?: string | null;
  capacity?: number | null;
  description?: string | null;
  location: string;
  province?: string | null;
  province_code?: string | null;
  province_type?: 'province' | 'region' | 'independent' | null;
  city_municipality?: string | null;
  city_municipality_code?: string | null;
  barangay?: string | null;
  barangay_code?: string | null;
  street_landmark?: string | null;
  price: number | string;
  status: RoomStatus;
  occupancy_status?: 'occupied' | 'vacant';
  current_tenant_count?: number;
  is_reserved?: boolean;
  average_rating?: number | string;
  review_count?: number;
  amenities: string[];
  images?: RoomImage[];
  landlord_id?: number | null;
  landlord?: {
    id: number;
    name: string;
    email?: string | null;
    phone?: string | null;
  } | null;
  active_lease?: {
    id: number;
    start_date: string;
    end_date?: string | null;
    monthly_rent: number | string;
    status: string;
    tenant?: { name: string } | null;
  } | null;
  current_leases?: NonNullable<Room['active_lease']>[];
  created_at?: string;
  updated_at?: string;
}

export interface RoomFormData {
  room_number: string;
  title: string;
  type?: string | null;
  capacity?: number | null;
  description?: string | null;
  location: string;
  province: string;
  province_code: string | null;
  province_type: 'province' | 'region' | 'independent';
  city_municipality: string;
  city_municipality_code: string;
  barangay: string;
  barangay_code: string;
  street_landmark: string;
  price: number;
  status: RoomStatus;
  amenities: string[];
}

