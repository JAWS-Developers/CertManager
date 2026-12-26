export type CertStatus =
  | 'none'
  | 'pending_validation'
  | 'issued'
  | 'expiring_soon'
  | 'expired'
  | 'cancelled'
  | 'error';

export type CertType = 'zerossl' | 'selfsigned';

export type VerificationMethod = 'http' | 'email';

export interface Service {
  id: string;
  name: string;
  description: string;
  domains: string[];
  cert_type?: CertType;
  /** Self-signed certificates only. */
  validity_days?: number;
  split_files: boolean;
  cert_path: string;
  ca_path: string;
  key_path: string;
  webroot_path: string;
  restart_command: string;
  restart_ssh_host: string;
  restart_ssh_user: string;
  restart_ssh_password: string;
  restart_ssh_sudo?: boolean;
  verification_method: VerificationMethod;
  /** Legacy single address, superseded by verification_emails. */
  verification_email: string;
  /** domain → address, only where it differs from the default. */
  verification_emails?: Record<string, string>;
  cert_id: string | null;
  cert_status: CertStatus;
  cert_expiry: string | null;
  last_updated: string;
  created_at: string;
}

export interface ServiceFormData {
  name: string;
  description: string;
  domains: string[];
  cert_type: CertType;
  /** Self-signed certificates only. */
  validity_days: number;
  split_files: boolean;
  cert_path: string;
  ca_path: string;
  key_path: string;
  webroot_path: string;
  restart_command: string;
  restart_ssh_host: string;
  restart_ssh_user: string;
  restart_ssh_password: string;
  /** Run the commands as root on the SSH host. */
  restart_ssh_sudo: boolean;
  verification_method: VerificationMethod;
  verification_email: string;
  verification_emails: Record<string, string>;
}

export interface CertActionResult {
  success: boolean;
  message?: string;
  error?: string;
  cert_id?: string;
  cert_status?: CertStatus;
  cert_expiry?: string;
  validation_url?: string;
  /** The post-install commands still have to be run, see restartService(). */
  restart_required?: boolean;
}

export type RestartOutcome =
  | { state: 'finished'; output: string; exit_code: number }
  /** The script was cut short, usually by the web server restart it caused. */
  | { state: 'interrupted' };

export interface Settings {
  zerossl_api_key?: string;
  zerossl_api_key_masked?: string;
  has_api_key: boolean;
  has_imap_config: boolean;
  imap_host?: string;
  imap_port?: number;
  imap_encryption?: string;
  imap_username?: string;
  imap_password_masked?: string;
}

export interface InboxEmail {
  uid: number;
  subject: string;
  links: string[];
  dcv_code: string;
  order_number: string;
}

export interface ReadInboxResult {
  success: boolean;
  error?: string;
  emails?: InboxEmail[];
  count?: number;
}

export interface PathCheckResult {
  valid: boolean;
  exists: boolean;
  writable: boolean;
  error?: string;
  note?: string;
}

export interface PathsValidationResult {
  success: boolean;
  cert_path: PathCheckResult | null;
  ca_path: PathCheckResult | null;
  key_path: PathCheckResult | null;
  webroot_path: PathCheckResult | null;
}
