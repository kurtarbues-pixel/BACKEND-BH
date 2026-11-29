import { Room } from './room';
import { User } from './auth';
import { Charge } from './billing';

export type LeaseStatus = 'draft' | 'active' | 'ended' | 'terminated';

export interface Lease {
  id: number;
  inquiry_id?: number | null;
  room_id: number;
  tenant_id: number;
  monthly_rent: number | string;
  outstanding_balance?: number | string;
  start_date: string;
  end_date?: string | null;
  status: LeaseStatus;
  agreement_status?: 'legacy' | 'draft' | 'pending' | 'accepted';
  agreement_accepted_at?: string | null;
  agreement_snapshot?: Record<string, string | null>;
  created_at?: string;
  updated_at?: string;
  tenant?: User;
  landlord?: User;
  room?: Room;
  charges?: Charge[];
}


export interface LeaseFormData {
  room_id: number;
  tenant_id: number;
  start_date: string;
  end_date?: string | null;
  monthly_rent?: number | null;
}

export interface UpdateLeaseFormData {
  start_date?: string;
  end_date?: string | null;
  monthly_rent?: number | null;
}

