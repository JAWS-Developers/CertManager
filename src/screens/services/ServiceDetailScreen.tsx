import { FC, useEffect, useState, useCallback } from 'react';
import { useParams, useNavigate, Link } from 'react-router-dom';
import { fetchService } from '../../api/services.api';
import {
  requestCertificate,
  verifyCertificate,
  installCertificate,
  restartService,
  renewCertificate,
  getCertStatus,
  publicCertUrl,
  readInbox,
  resendVerification,
} from '../../api/certificates.api';
import { StatusBadge } from '../../components/StatusBadge/StatusBadge';
import { defaultVerificationEmail, emailCoversDomain } from '../../helpers/verificationEmail';
import { useNotification } from '../../contexts/NotificationContext';
import type { Service, CertActionResult, InboxEmail } from '../../types/service.types';
import './ServiceDetailScreen.css';

interface LogEntry {
  time: string;
  message: string;
  type: 'info' | 'success' | 'error' | 'warning';
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '—';
  return new Date(dateStr).toLocaleDateString('en-GB', {
    day: '2-digit', month: 'short', year: 'numeric',
  });
}

function daysUntilExpiry(expiry: string | null): number | null {
  if (!expiry) return null;
  const ms = new Date(expiry).getTime() - Date.now();
  return Math.ceil(ms / (1000 * 60 * 60 * 24));
}

export const ServiceDetailScreen: FC = () => {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const { notify } = useNotification();

  const [service, setService] = useState<Service | null>(null);
  const [loading, setLoading] = useState(true);
  const [actionLoading, setActionLoading] = useState(false);
  const [logs, setLogs] = useState<LogEntry[]>([]);
  const [lastResult, setLastResult] = useState<CertActionResult | null>(null);
  const [restartOutput, setRestartOutput] = useState('');
  const [inboxEmails, setInboxEmails] = useState<InboxEmail[] | null>(null);
  const [inboxLoading, setInboxLoading] = useState(false);
  const [copiedKey, setCopiedKey] = useState<string | null>(null);

  const addLog = (message: string, type: LogEntry['type'] = 'info') => {
    setLogs((prev) => [
      ...prev,
      { time: new Date().toLocaleTimeString(), message, type },
    ]);
  };

  const load = useCallback(() => {
    if (!id) return;
    fetchService(id)
      .then((s) => {
        if (!s) { navigate('/services'); return; }
        setService(s);
      })
      .catch(() => notify('Failed to load service', 'error'))
      .finally(() => setLoading(false));
  }, [id, navigate, notify]);

  useEffect(() => { load(); }, [load]);

  // Kept apart from the install result: the certificate is already in place, so
  // a problem here must not read as a failed installation.
  const runPostInstall = async (serviceId: string) => {
    addLog('Running post-install commands… (this can take a while, e.g. with slow SSH logins)');
    try {
      const outcome = await restartService(serviceId);
      if (outcome.state === 'interrupted') {
        addLog('The server is online, but the commands reported no result: normal if they restarted this web server, otherwise check them.', 'warning');
        notify('Certificate installed, server back online', 'success');
        return;
      }
      setRestartOutput(outcome.output);
      if (outcome.exit_code === 0) {
        addLog('Post-install commands completed.', 'success');
      } else {
        addLog(`Post-install commands failed (exit code ${outcome.exit_code}).`, 'error');
        notify('Certificate installed, but the post-install commands failed', 'error');
      }
    } catch (e: unknown) {
      const msg = e instanceof Error ? e.message : 'Post-install commands failed';
      addLog(msg, 'error');
      notify(msg, 'error');
    }
  };

  const handleAction = async (
    label: string,
    fn: (serviceId: string) => Promise<CertActionResult>,
  ) => {
    if (!id) return;
    setActionLoading(true);
    setRestartOutput('');
    addLog(`Starting: ${label}…`);
    try {
      const result = await fn(id);
      setLastResult(result);
      if (result.success) {
        addLog(result.message ?? `${label} completed successfully.`, 'success');
        notify(`${label} successful`, 'success');
        if (result.restart_required) await runPostInstall(id);
      } else {
        addLog(result.error ?? `${label} failed.`, 'error');
        notify(result.error ?? `${label} failed`, 'error');
      }
      // Refresh service data
      fetchService(id).then((s) => s && setService(s));
    } catch (e: unknown) {
      const msg = e instanceof Error ? e.message : 'Unknown error';
      addLog(msg, 'error');
      notify(msg, 'error');
    } finally {
      setActionLoading(false);
    }
  };

  const handleRefreshStatus = async () => {
    if (!id) return;
    setActionLoading(true);
    try {
      await getCertStatus(id);
      const s = await fetchService(id);
      if (s) setService(s);
      notify('Status refreshed', 'success');
    } catch {
      notify('Failed to refresh status', 'error');
    } finally {
      setActionLoading(false);
    }
  };

  const handleCopyCertLink = async () => {
    if (!id) return;
    try {
      await navigator.clipboard.writeText(publicCertUrl(id));
      notify('Link copied', 'success');
    } catch {
      notify('Copy failed: right-click the download button and copy its link', 'error');
    }
  };

  const handleReadInbox = async () => {
    if (!id) return;
    setInboxLoading(true);
    try {
      const result = await readInbox(id);
      if (result.success) {
        setInboxEmails(result.emails ?? []);
        if ((result.count ?? 0) === 0) {
          notify('No ZeroSSL verification emails found in the inbox', 'info');
        } else {
          notify(`Found ${result.count} verification email(s)`, 'success');
        }
      } else {
        notify(result.error ?? 'Failed to read inbox', 'error');
      }
    } catch {
      notify('Failed to connect to inbox', 'error');
    } finally {
      setInboxLoading(false);
    }
  };

  const handleResendVerification = async () => {
    if (!id) return;
    setActionLoading(true);
    try {
      const result = await resendVerification(id);
      if (result.success) {
        addLog(result.message ?? 'Verification email resent', 'success');
        notify(result.message ?? 'Verification email resent', 'success');
      } else {
        const msg = result.error ?? 'Failed to resend verification email';
        addLog(msg, 'error');
        notify(msg, 'error');
      }
    } catch {
      notify('Failed to resend verification email', 'error');
    } finally {
      setActionLoading(false);
    }
  };

  const openVerification = async (url: string, dcvCode: string, key: string) => {
    // Copy the DCV code first, then open the link — user just pastes on the page
    try {
      if (dcvCode) {
        await navigator.clipboard.writeText(dcvCode);
        setCopiedKey(key);
        setTimeout(() => setCopiedKey(null), 3000);
      }
    } catch {
      // clipboard not available — proceed anyway
    }
    window.open(url, '_blank', 'noopener,noreferrer');
  };

  if (loading) {
    return (
      <div style={{ textAlign: 'center', padding: 80 }}>
        <div className="spinner" style={{ margin: '0 auto', width: 32, height: 32, borderWidth: 3 }} />
      </div>
    );
  }

  if (!service) return null;

  const days = daysUntilExpiry(service.cert_expiry);
  const isSelfSigned = service.cert_type === 'selfsigned';
  const canRequest = service.cert_status === 'none' || service.cert_status === 'error' || service.cert_status === 'cancelled'
    || (isSelfSigned && service.cert_status === 'pending_validation'); // left over from a ZeroSSL request
  const canVerify = !isSelfSigned && service.cert_status === 'pending_validation';
  const canInstall = service.cert_status === 'pending_validation' || service.cert_status === 'issued' || (isSelfSigned && service.cert_status === 'expiring_soon');
  const canRenew = service.cert_status === 'issued' || service.cert_status === 'expiring_soon' || service.cert_status === 'expired';

  return (
    <div className="detail-screen">
      {/* Header */}
      <div className="page-header">
        <div>
          <div className="breadcrumb">
            <Link to="/services">Services</Link>
            <span>/</span>
            <span>{service.name}</span>
          </div>
          <h1>{service.name}</h1>
          {service.description && <p className="page-subtitle">{service.description}</p>}
        </div>
        <div className="header-actions">
          <Link to={`/services/${service.id}/edit`} className="btn-secondary" style={{ textDecoration: 'none', padding: '8px 14px', borderRadius: 8, border: '1px solid var(--border)', background: 'var(--bg-card)', color: 'var(--text-primary)', display: 'inline-flex', alignItems: 'center', gap: 6, fontSize: 14 }}>
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
              <path d="M11 4H4a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2v-7"/>
              <path d="M18.5 2.5a2.121 2.121 0 0 1 3 3L12 15l-4 1 1-4 9.5-9.5z"/>
            </svg>
            Edit
          </Link>
        </div>
      </div>

      <div className="detail-grid">
        {/* Left column */}
        <div className="detail-left">
          {/* Certificate Status Card */}
          <div className="card cert-status-card">
            <div className="cert-status-header">
              <h3>Certificate Status</h3>
              <button className="btn-ghost btn-sm" onClick={handleRefreshStatus} disabled={actionLoading} title="Refresh status from ZeroSSL">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                  <polyline points="23 4 23 10 17 10"/>
                  <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
                </svg>
                Refresh
              </button>
            </div>

            <div className="cert-status-body">
              <StatusBadge status={service.cert_status} />

              {service.cert_expiry && (
                <div className="cert-expiry">
                  <span className="cert-expiry-label">Expires</span>
                  <span className="cert-expiry-date" style={{
                    color: days !== null && days < 14 ? 'var(--accent-red)' : days !== null && days < 30 ? 'var(--accent-yellow)' : 'var(--text-primary)',
                  }}>
                    {formatDate(service.cert_expiry)}
                    {days !== null && (
                      <span style={{ fontSize: 12, color: 'var(--text-muted)', marginLeft: 8 }}>
                        ({days > 0 ? `${days} days` : 'expired'})
                      </span>
                    )}
                  </span>
                </div>
              )}

              {service.cert_id && (
                <div className="cert-id">
                  <span className="cert-expiry-label">Cert ID</span>
                  <code style={{ fontSize: 11, color: 'var(--text-muted)' }}>{service.cert_id}</code>
                </div>
              )}
            </div>

            {/* Action Buttons */}
            <div className="cert-actions">
              {canRequest && (
                <button
                  className="btn-primary cert-action-btn"
                  onClick={() => handleAction(isSelfSigned ? 'Generate Certificate' : 'Request Certificate', requestCertificate)}
                  disabled={actionLoading}
                >
                  {actionLoading ? <span className="spinner" /> : (
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/>
                    </svg>
                  )}
                  {isSelfSigned ? 'Generate Certificate' : 'Request Certificate'}
                </button>
              )}

              {canVerify && (
                <button
                  className="btn-warning cert-action-btn"
                  onClick={() => handleAction('Verify Domain', verifyCertificate)}
                  disabled={actionLoading}
                >
                  {actionLoading ? <span className="spinner" /> : (
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <polyline points="9 11 12 14 22 4"/><path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11"/>
                    </svg>
                  )}
                  Check Verification
                </button>
              )}

              {canVerify && service.verification_method === 'email' && (
                <>
                  <button
                    className="btn-secondary cert-action-btn"
                    onClick={handleReadInbox}
                    disabled={inboxLoading || actionLoading}
                    title="Read the inbox and show verification links and DCV codes without clicking them"
                  >
                    {inboxLoading ? <span className="spinner" /> : (
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                        <path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
                        <polyline points="22,6 12,13 2,6"/>
                        <line x1="12" y1="13" x2="12" y2="20"/>
                      </svg>
                    )}
                    📋 Show Links & Codes
                  </button>
                  <button
                    className="btn-secondary cert-action-btn"
                    onClick={handleResendVerification}
                    disabled={actionLoading || inboxLoading}
                    title="Resend the ZeroSSL verification email (use if the original was deleted by mistake)"
                  >
                    {actionLoading ? <span className="spinner" /> : (
                      <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                        <polyline points="1 4 1 10 7 10"/>
                        <path d="M3.51 15a9 9 0 1 0 .49-5.4L1 10"/>
                      </svg>
                    )}
                    📨 Resend Email
                  </button>
                </>
              )}

              {canInstall && (
                <button
                  className="btn-success cert-action-btn"
                  onClick={() => handleAction('Install Certificate', installCertificate)}
                  disabled={actionLoading}
                >
                  {actionLoading ? <span className="spinner" /> : (
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/>
                      <polyline points="7 10 12 15 17 10"/>
                      <line x1="12" y1="15" x2="12" y2="3"/>
                    </svg>
                  )}
                  {isSelfSigned ? 'Install' : 'Download & Install'}
                </button>
              )}

              {canRenew && (
                <button
                  className="btn-warning cert-action-btn"
                  onClick={() => handleAction('Renew Certificate', renewCertificate)}
                  disabled={actionLoading}
                >
                  {actionLoading ? <span className="spinner" /> : (
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2">
                      <polyline points="23 4 23 10 17 10"/>
                      <path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>
                    </svg>
                  )}
                  Renew Certificate
                </button>
              )}
            </div>

            {/* Public certificate */}
            {canRenew && (
              <div className="public-cert">
                <div className="public-cert-actions">
                  <a className="btn-secondary" href={publicCertUrl(service.id)} target="_blank" rel="noreferrer">
                    ⬇ Download certificate
                  </a>
                  <button className="btn-secondary" onClick={handleCopyCertLink}>🔗 Copy link</button>
                </div>
                <p>
                  Public certificate only, without the private key. The link works without login.
                  {isSelfSigned && (
                    <>
                      {' '}To avoid browser warnings, open the file on each computer and install it.
                      {' '}<strong>Windows:</strong> Install Certificate → Local Machine → Trusted Root Certification Authorities.
                      {' '}<strong>macOS:</strong> add it to the System keychain and set it to Always Trust.
                      {' '}Repeat after every renewal.
                    </>
                  )}
                </p>
              </div>
            )}

            {/* Last result */}
            {lastResult && (
              <div className={`last-result ${lastResult.success ? 'success-box' : 'error-box'}`} style={{ marginTop: 16 }}>
                {lastResult.success ? lastResult.message : lastResult.error}
                {lastResult.validation_url && (
                  <div style={{ marginTop: 8, fontFamily: 'monospace', fontSize: 12 }}>
                    Validation URL: <a href={lastResult.validation_url} target="_blank" rel="noreferrer">{lastResult.validation_url}</a>
                  </div>
                )}
                {restartOutput && (
                  <pre className="restart-output">{restartOutput}</pre>
                )}
              </div>
            )}
          </div>

          {/* Activity Log */}
          {logs.length > 0 && (
            <div className="card" style={{ marginTop: 20 }}>
              <h3 style={{ marginBottom: 12 }}>Activity Log</h3>
              <div className="activity-log">
                {logs.map((entry, i) => (
                  <div key={i} className={`log-entry log-${entry.type}`}>
                    <span className="log-time">{entry.time}</span>
                    <span className="log-message">{entry.message}</span>
                  </div>
                ))}
              </div>
            </div>
          )}

          {/* Inbox preview panel */}
          {inboxEmails !== null && (
            <div className="card" style={{ marginTop: 20 }}>
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 12 }}>
                <h3 style={{ margin: 0 }}>📧 Verification Inbox</h3>
                <button className="btn-ghost btn-sm" onClick={() => setInboxEmails(null)}>✕ Close</button>
              </div>

              {inboxEmails.length === 0 ? (
                <p style={{ color: 'var(--text-muted)', fontSize: 14, margin: 0 }}>
                  No ZeroSSL verification emails found. The email may not have arrived yet — try again in a moment.
                </p>
              ) : (
                <>
                  <p style={{ color: 'var(--text-muted)', fontSize: 12, margin: '0 0 12px 0' }}>
                    ℹ️ These emails have been removed from the inbox. Use <strong>📨 Resend Email</strong> if you need a new copy.
                  </p>
                  <div className="inbox-emails">
                  {inboxEmails.map((email, idx) => (
                    <div key={email.uid} className="inbox-email-item">
                      <div className="inbox-email-subject">
                        <span className="inbox-email-num">#{idx + 1}</span>
                        {email.subject || '(no subject)'}
                      </div>

                      {email.dcv_code && (
                        <div className="inbox-field-row">
                          <span className="inbox-field-label">DCV Code</span>
                          <code className="inbox-field-value inbox-code-highlight">{email.dcv_code}</code>
                        </div>
                      )}

                      <div className="inbox-links">
                        {email.links.map((url, li) => (
                          <button
                            key={li}
                            className={`btn-open-verification${copiedKey === `open-${email.uid}-${li}` ? ' copied' : ''}`}
                            onClick={() => openVerification(url, email.dcv_code, `open-${email.uid}-${li}`)}
                            title={url}
                          >
                            {copiedKey === `open-${email.uid}-${li}` ? (
                              <>✓ Code copied — paste it on the page</>
                            ) : (
                              <>
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2.5">
                                  <path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/>
                                  <polyline points="15 3 21 3 21 9"/>
                                  <line x1="10" y1="14" x2="21" y2="3"/>
                                </svg>
                                Open Verification{email.dcv_code ? ' & Copy Code' : ''}
                              </>
                            )}
                          </button>
                        ))}
                      </div>
                    </div>
                  ))}
                  </div>
                </>
              )}
            </div>
          )}
        </div>

        {/* Right column – Service info */}
        <div className="detail-right">
          <div className="card">
            <h3 style={{ marginBottom: 16 }}>Service Configuration</h3>

            <div className="info-row">
              <span className="info-label">Domains</span>
              <div className="domains-list">
                {service.domains.map((d) => (
                  <span key={d} className="tag">{d}</span>
                ))}
              </div>
            </div>

            <div className="info-row">
              <span className="info-label">Certificate Path</span>
              <code className="info-code">{service.cert_path || 'Kept by CertManager'}</code>
            </div>

            <div className="info-row">
              <span className="info-label">Certificate Type</span>
              <span style={{ color: 'var(--text-primary)', fontSize: 14 }}>
                {isSelfSigned ? `Self-signed (${service.validity_days ?? 365} days)` : 'ZeroSSL'}
              </span>
            </div>

            {!isSelfSigned && (
              <div className="info-row">
                <span className="info-label">Verification Method</span>
                <span style={{ color: 'var(--text-primary)', fontSize: 14 }}>
                  {service.verification_method === 'http' ? '🌐 HTTP File' : '📧 Email'}
                </span>
              </div>
            )}

            {!isSelfSigned && service.verification_method === 'http' && service.webroot_path && (
              <div className="info-row">
                <span className="info-label">Webroot Path</span>
                <code className="info-code">{service.webroot_path}</code>
              </div>
            )}

            {!isSelfSigned && service.verification_method === 'email' && (
              <div className="info-row">
                <span className="info-label">Verification Emails</span>
                <div className="domains-list">
                  {[...new Set(service.domains.map((d) => (
                    service.verification_emails?.[d]
                    || (emailCoversDomain(service.verification_email, d) ? service.verification_email : defaultVerificationEmail(d))
                  )))].map((email) => (
                    <span key={email} className="tag">{email}</span>
                  ))}
                </div>
              </div>
            )}

            {service.restart_command && (
              <div className="info-row">
                <span className="info-label">Post-install Commands</span>
                <code className="info-code" style={{ whiteSpace: 'pre-wrap' }}>{service.restart_command}</code>
              </div>
            )}

            <div className="info-row" style={{ borderBottom: 'none' }}>
              <span className="info-label">Created</span>
              <span style={{ color: 'var(--text-secondary)', fontSize: 13 }}>{formatDate(service.created_at)}</span>
            </div>
          </div>

          {/* Workflow Guide */}
          <div className="card" style={{ marginTop: 20 }}>
            <h3 style={{ marginBottom: 16 }}>Certificate Workflow</h3>
            <div className="workflow-steps">
              {[
                { num: 1, label: isSelfSigned ? 'Generate' : 'Request', desc: isSelfSigned ? 'Create the key and the self-signed certificate' : 'Generate CSR and request cert from ZeroSSL', done: service.cert_status !== 'none' },
                { num: 2, label: 'Verify', desc: 'Prove domain ownership via HTTP file or email', done: service.cert_status === 'issued' || service.cert_status === 'expiring_soon' },
                { num: 3, label: 'Install', desc: 'Download, bundle, and install to cert path', done: service.cert_status === 'issued' || service.cert_status === 'expiring_soon' },
                { num: 4, label: 'Post-install', desc: 'Run the post-install commands automatically', done: service.cert_status === 'issued' || service.cert_status === 'expiring_soon' },
              ].filter((step) => !(isSelfSigned && step.num === 2)).map((step) => (
                <div key={step.num} className={`workflow-step ${step.done ? 'done' : ''}`}>
                  <div className="step-num">{step.done ? '✓' : step.num}</div>
                  <div className="step-content">
                    <strong>{step.label}</strong>
                    <span>{step.desc}</span>
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      </div>
    </div>
  );
};
