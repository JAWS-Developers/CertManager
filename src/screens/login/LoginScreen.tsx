import { FC } from 'react';
import { LOGIN_URL } from '../../api/auth.api';
import './LoginScreen.css';

interface Props {
  /** Set when the login state could not be read at all. */
  error?: string;
  onRetry?: () => void;
}

const LOGIN_ERRORS: Record<string, string> = {
  provider: 'The login provider cannot be reached. Try again in a moment.',
  failed: 'Sign-in failed. Try again; if it keeps failing, check the server log.',
};

export const LoginScreen: FC<Props> = ({ error, onRetry }) => {
  const loginError = new URLSearchParams(window.location.search).get('login_error');
  const message = error ?? (loginError ? LOGIN_ERRORS[loginError] ?? LOGIN_ERRORS.failed : null);

  return (
    <div className="login-screen">
      <div className="card login-card">
        <svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="var(--accent-blue)" strokeWidth="2">
          <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/>
          <path d="M7 11V7a5 5 0 0 1 10 0v4"/>
        </svg>
        <h1>CertManager</h1>
        {message && <div className="error-box" role="alert">{message}</div>}
        {onRetry ? (
          <button className="btn-primary login-button" onClick={onRetry}>Retry</button>
        ) : (
          <a className="btn-primary login-button" href={LOGIN_URL}>Sign in with SSO</a>
        )}
      </div>
    </div>
  );
};
