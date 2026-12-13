import api from '../api/axios';
import { unwrapApiData } from './serviceHelpers';

export interface AccountActivityItem {
  id: number;
  action: string;
  auditable_type: string;
  auditable_id: number | null;
  changes: Record<string, unknown>;
  created_at: string | null;
}

export interface AccountActivityPage {
  items: AccountActivityItem[];
  meta: {
    current_page: number;
    per_page: number;
    total: number;
    last_page: number;
  };
}

export interface AccountProfileInput {
  name: string;
  email: string;
}

export interface AccountPasswordInput {
  current_password: string;
  password: string;
  password_confirmation: string;
}

function toItem(raw: unknown): AccountActivityItem {
  const row = (typeof raw === 'object' && raw !== null ? raw : {}) as Record<string, unknown>;

  return {
    id: Number(row.id ?? 0),
    action: String(row.action ?? ''),
    auditable_type: String(row.auditable_type ?? ''),
    auditable_id: row.auditable_id == null ? null : Number(row.auditable_id),
    changes: (typeof row.changes === 'object' && row.changes !== null ? row.changes : {}) as Record<string, unknown>,
    created_at: typeof row.created_at === 'string' ? row.created_at : null,
  };
}

export const accountService = {
  async updateProfile(input: AccountProfileInput) {
    const response = await api.patch('/v1/account/profile', input);

    return unwrapApiData<{ id: number; name: string; email: string; role?: string }>(response.data);
  },

  async updatePassword(input: AccountPasswordInput) {
    await api.put('/v1/account/password', input);
  },

  async getActivity(page = 1, perPage = 10): Promise<AccountActivityPage> {
    const response = await api.get('/v1/account/activity', {
      params: { page, per_page: perPage },
    });

    const payload = response.data ?? {};
    const rawItems = Array.isArray(payload.data) ? payload.data : [];
    const rawMeta = (payload.meta ?? {}) as Record<string, unknown>;

    return {
      items: rawItems.map(toItem),
      meta: {
        current_page: Number(rawMeta.current_page ?? page),
        per_page: Number(rawMeta.per_page ?? perPage),
        total: Number(rawMeta.total ?? rawItems.length),
        last_page: Number(rawMeta.last_page ?? 1),
      },
    };
  },
};

export default accountService;
