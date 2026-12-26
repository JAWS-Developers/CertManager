import { API_BASE } from '../config/config';

/** Fired when the backend says the login session is missing or expired. */
export const UNAUTHORIZED_EVENT = 'certmanager:unauthorized';

export async function apiFetch(path: string, init?: RequestInit): Promise<Response> {
  const res = await fetch(`${API_BASE}${path}`, init);
  if (res.status === 401) {
    window.dispatchEvent(new Event(UNAUTHORIZED_EVENT));
    throw new Error('Session expired, please sign in again');
  }
  return res;
}
