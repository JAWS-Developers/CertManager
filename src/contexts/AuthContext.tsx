import { createContext, FC, ReactNode, useCallback, useContext, useEffect, useState } from 'react';
import { AuthState, fetchAuthState, logout } from '../api/auth.api';
import { UNAUTHORIZED_EVENT } from '../api/http';
import { LoginScreen } from '../screens/login/LoginScreen';

interface AuthContextProps {
  auth: AuthState;
  signOut: () => Promise<void>;
}

const AuthContext = createContext<AuthContextProps | undefined>(undefined);

// eslint-disable-next-line react-refresh/only-export-components
export const useAuth = (): AuthContextProps => {
  const context = useContext(AuthContext);
  if (!context) throw new Error('useAuth must be used inside AuthProvider');
  return context;
};

/** Renders the app only when the user is signed in (or login is not configured). */
export const AuthProvider: FC<{ children: ReactNode }> = ({ children }) => {
  const [auth, setAuth] = useState<AuthState | null>(null);
  const [error, setError] = useState<string | null>(null);

  const load = useCallback(() => {
    setError(null);
    fetchAuthState()
      .then(setAuth)
      .catch((e: unknown) => setError(e instanceof Error ? e.message : 'Server unreachable'));
  }, []);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    const onUnauthorized = () => setAuth({ enabled: true, authenticated: false, user: null });
    window.addEventListener(UNAUTHORIZED_EVENT, onUnauthorized);
    return () => window.removeEventListener(UNAUTHORIZED_EVENT, onUnauthorized);
  }, []);

  const signOut = async () => {
    const logoutUrl = await logout();
    window.location.assign(logoutUrl ?? '/');
  };

  if (error) return <LoginScreen error={error} onRetry={load} />;
  if (!auth) {
    return (
      <div style={{ textAlign: 'center', padding: 80 }}>
        <div className="spinner" style={{ margin: '0 auto', width: 32, height: 32, borderWidth: 3 }} />
      </div>
    );
  }
  if (auth.enabled && !auth.authenticated) return <LoginScreen />;

  return <AuthContext.Provider value={{ auth, signOut }}>{children}</AuthContext.Provider>;
};
