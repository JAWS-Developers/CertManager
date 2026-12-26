import { API_BASE } from '../config/config';
import { apiFetch } from './http';

export interface AuthUser {
  name: string;
  email: string;
}

export interface AuthState {
  /** False when no OIDC provider is configured: the app is then open to anyone. */
  enabled: boolean;
  authenticated: boolean;
  user: AuthUser | null;
}

export const LOGIN_URL = `${API_BASE}/auth.php?action=login`;

export async function fetchAuthState(): Promise<AuthState> {
  const res = await apiFetch('/auth.php?action=me');
  const data = await res.json();
  if (!data.success) throw new Error(data.error ?? 'Failed to check the login state');
  return data;
}

/** Close the session; returns the provider's logout page, if there is one. */
export async function logout(): Promise<string | null> {
  const res = await apiFetch('/auth.php?action=logout', { method: 'POST' });
  const data = await res.json();
  return data.logout_url ?? null;
}
