import { API_BASE } from '../config/config';
import { apiFetch } from './http';
import type { CertActionResult, ReadInboxResult, RestartOutcome, Settings } from '../types/service.types';

const headers = { 'Content-Type': 'application/json' };

/** Public link (no login) to download the certificate, without its private key. */
export function publicCertUrl(serviceId: string): string {
  return `${window.location.origin}${API_BASE}/public-cert.php?id=${encodeURIComponent(serviceId)}`;
}

export async function requestCertificate(serviceId: string): Promise<CertActionResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'request', service_id: serviceId }),
  });
  return res.json();
}

export async function verifyCertificate(serviceId: string): Promise<CertActionResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'verify', service_id: serviceId }),
  });
  return res.json();
}

export async function installCertificate(serviceId: string): Promise<CertActionResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'install', service_id: serviceId }),
  });
  return res.json();
}

const sleep = (ms: number) => new Promise((resolve) => setTimeout(resolve, ms));

const RESTART_POLL_MS = 2000;
/** The commands may take minutes: slow LDAP logins, containers to restart… */
const RESTART_MAX_POLLS = 300;
/** Consecutive polls without an answer before the server counts as down. */
const RESTART_MAX_UNREACHABLE = 45;

/**
 * Run the service's post-install commands.
 *
 * If they restart the web server that serves this app, the request is cut
 * off. That is expected, so wait for the server and ask it what happened.
 */
export async function restartService(serviceId: string): Promise<RestartOutcome> {
  const restartId = `${Date.now()}-${Math.random().toString(36).slice(2)}`;

  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'restart', service_id: serviceId, restart_id: restartId }),
  }).catch(() => null);
  // No JSON body means a proxy answered in place of the restarting backend
  const data = await res?.json().catch(() => null);
  if (data?.success) return data.restart;
  if (data) throw new Error(data.error ?? 'Post-install commands failed');

  let unreachable = 0;
  for (let i = 0; i < RESTART_MAX_POLLS; i++) {
    await sleep(RESTART_POLL_MS);
    const status = await apiFetch(
      `/cert.php?action=restart_status&service_id=${encodeURIComponent(serviceId)}`,
    ).then((r) => r.json()).catch(() => null);

    if (!status?.success) {
      if (++unreachable >= RESTART_MAX_UNREACHABLE) {
        throw new Error('The server is unreachable since the post-install commands started');
      }
      continue;
    }
    unreachable = 0;
    if (status.restart?.id !== restartId) {
      throw new Error('The request to run the post-install commands did not reach the server');
    }
    if (status.restart.state !== 'running') return status.restart;
  }
  throw new Error('The post-install commands are still running: check them on the server');
}

export async function renewCertificate(serviceId: string): Promise<CertActionResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'renew', service_id: serviceId }),
  });
  return res.json();
}

/**
 * Read the configured IMAP inbox for ZeroSSL verification emails and return
 * the links and DCV codes found in them WITHOUT clicking anything.
 */
export async function readInbox(serviceId: string): Promise<ReadInboxResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'read_inbox', service_id: serviceId }),
  });
  return res.json();
}

/**
 * Re-trigger the ZeroSSL verification email for the certificate already
 * associated with a service (useful when the original email was deleted).
 */
export async function resendVerification(serviceId: string): Promise<CertActionResult> {
  const res = await apiFetch('/cert.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'resend_verification', service_id: serviceId }),
  });
  return res.json();
}

export async function getCertStatus(serviceId: string): Promise<CertActionResult & { cert?: unknown }> {
  const res = await apiFetch(`/cert.php?action=status&service_id=${encodeURIComponent(serviceId)}`);
  return res.json();
}

export async function fetchSettings(): Promise<Settings> {
  const res = await apiFetch('/settings.php');
  const data = await res.json();
  return data.settings ?? { has_api_key: false, has_imap_config: false };
}

export async function saveSettings(settings: Record<string, string | number>): Promise<void> {
  const res = await apiFetch('/settings.php', {
    method: 'POST',
    headers,
    body: JSON.stringify(settings),
  });
  const data = await res.json();
  if (!data.success) throw new Error(data.error ?? 'Failed to save settings');
}

export async function testImapConnection(
  imapSettings: Partial<{
    imap_host: string;
    imap_port: number;
    imap_encryption: string;
    imap_username: string;
    imap_password: string;
  }>
): Promise<{ message: string }> {
  const res = await apiFetch('/settings.php', {
    method: 'POST',
    headers,
    body: JSON.stringify({ action: 'test_imap', ...imapSettings }),
  });
  const data = await res.json();
  if (!data.success) throw new Error(data.error ?? 'Connection test failed');
  return data;
}
