<?php

/**
 * OpenID Connect login (Authorization Code flow + PKCE) backed by a PHP session.
 *
 * Works with any compliant provider; written for authentik.
 *
 * Settings are read from environment variables (OIDC_ISSUER, OIDC_CLIENT_ID,
 * OIDC_CLIENT_SECRET, OIDC_REDIRECT_URI) or from backend/config.local.php.
 * With no setting at all, login is disabled. With only some of them set, every
 * request is refused, so a typo can never leave the application open.
 */
class OidcAuth
{
    private const KEYS             = ['issuer', 'client_id', 'client_secret', 'redirect_uri'];
    private const SESSION_LIFETIME = 8 * 3600;
    private const CLOCK_SKEW       = 60;

    /** @var array<string, string> */
    private array $config = [];

    /** @param array<string, mixed> $fileConfig The "oidc" section of config.local.php. */
    public function __construct(array $fileConfig = [])
    {
        foreach (self::KEYS as $key) {
            $env   = getenv('OIDC_' . strtoupper($key));
            $value = trim((string) ($env !== false && $env !== '' ? $env : ($fileConfig[$key] ?? '')));
            if ($value !== '') {
                $this->config[$key] = $value;
            }
        }
    }

    public function isEnabled(): bool
    {
        return $this->config !== [];
    }

    /** @return list<string> Names of the settings that are still missing. */
    public function missingSettings(): array
    {
        return array_values(array_diff(self::KEYS, array_keys($this->config)));
    }

    /** @return array{name: string, email: string}|null */
    public function currentUser(): ?array
    {
        $this->startSession();
        $user    = $_SESSION['user'] ?? null;
        $expires = $_SESSION['expires_at'] ?? 0;
        // Release the session lock: a long restart must not block other requests.
        session_write_close();

        return ($user !== null && $expires > time()) ? $user : null;
    }

    /** Start a login and return the provider URL to redirect the browser to. */
    public function beginLogin(): string
    {
        $endpoint = $this->discover()['authorization_endpoint'];
        $login    = [
            'state'    => $this->randomToken(),
            'nonce'    => $this->randomToken(),
            'verifier' => $this->randomToken(),
        ];

        $this->startSession();
        $_SESSION['oidc_login'] = $login;
        session_write_close();

        return $this->appendQuery($endpoint, [
            'response_type'         => 'code',
            'client_id'             => $this->config['client_id'],
            'redirect_uri'          => $this->config['redirect_uri'],
            'scope'                 => 'openid profile email',
            'state'                 => $login['state'],
            'nonce'                 => $login['nonce'],
            'code_challenge'        => $this->base64UrlEncode(hash('sha256', $login['verifier'], true)),
            'code_challenge_method' => 'S256',
        ]);
    }

    /**
     * Handle the provider's redirect back to us and open the user session.
     *
     * @param array<string, mixed> $query
     * @throws RuntimeException when the login cannot be trusted.
     */
    public function completeLogin(array $query): void
    {
        $this->startSession();
        $login = $_SESSION['oidc_login'] ?? null;
        unset($_SESSION['oidc_login']); // single use
        session_write_close();

        $state = $query['state'] ?? '';
        if (!$login || !is_string($state) || !hash_equals($login['state'], $state)) {
            throw new RuntimeException('Invalid or expired login state');
        }
        if (isset($query['error'])) {
            throw new RuntimeException('Provider returned an error: ' . json_encode($query['error']));
        }
        if (!is_string($query['code'] ?? null) || $query['code'] === '') {
            throw new RuntimeException('Provider returned no authorization code');
        }

        $provider = $this->discover();
        $tokens   = $this->httpJson($provider['token_endpoint'], [
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'redirect_uri'  => $this->config['redirect_uri'],
            'client_id'     => $this->config['client_id'],
            'client_secret' => $this->config['client_secret'],
            'code_verifier' => $login['verifier'],
        ]);

        $idToken = $tokens['id_token'] ?? '';
        $claims  = $this->validateIdToken($idToken, $provider['issuer'], $login['nonce']);

        $this->startSession();
        session_regenerate_id(true); // prevent session fixation
        $_SESSION['user'] = [
            'name'  => (string) ($claims['name'] ?? $claims['preferred_username'] ?? $claims['email'] ?? $claims['sub']),
            'email' => (string) ($claims['email'] ?? ''),
        ];
        $_SESSION['id_token']   = $idToken;
        $_SESSION['expires_at'] = time() + self::SESSION_LIFETIME;
        session_write_close();
    }

    /** Close the local session; returns the provider's logout URL, if it has one. */
    public function logout(): ?string
    {
        $this->startSession();
        $idToken  = $_SESSION['id_token'] ?? '';
        $_SESSION = [];
        session_destroy();

        try {
            $endpoint = $this->discover()['end_session_endpoint'] ?? null;
        } catch (RuntimeException) {
            return null; // the local logout is done, the provider is just unreachable
        }
        if (!$endpoint || $idToken === '') {
            return null;
        }
        return $this->appendQuery($endpoint, [
            'id_token_hint'            => $idToken,
            'post_logout_redirect_uri' => $this->appBaseUrl(),
        ]);
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    /**
     * Check the ID token claims.
     *
     * The token comes straight from the token endpoint over verified TLS, so
     * OpenID Connect Core 3.1.3.7 (6) lets TLS stand in for the signature check.
     * requireSecureUrl() is what guarantees that TLS is really there.
     *
     * @return array<string, mixed>
     */
    private function validateIdToken(string $jwt, string $issuer, string $nonce): array
    {
        $parts  = explode('.', $jwt);
        $claims = count($parts) === 3
            ? json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true)
            : null;
        if (!is_array($claims)) {
            throw new RuntimeException('Provider returned no valid ID token');
        }

        $clientId = $this->config['client_id'];
        $audience = (array) ($claims['aud'] ?? []);

        if (($claims['iss'] ?? null) !== $issuer) {
            throw new RuntimeException('ID token has the wrong issuer');
        }
        if (!in_array($clientId, $audience, true)) {
            throw new RuntimeException('ID token was issued to another client');
        }
        if ((count($audience) > 1 || isset($claims['azp'])) && ($claims['azp'] ?? null) !== $clientId) {
            throw new RuntimeException('ID token has the wrong authorized party');
        }
        if ((int) ($claims['exp'] ?? 0) < time() - self::CLOCK_SKEW) {
            throw new RuntimeException('ID token is expired');
        }
        if (!is_string($claims['nonce'] ?? null) || !hash_equals($nonce, $claims['nonce'])) {
            throw new RuntimeException('ID token has the wrong nonce');
        }
        if (empty($claims['sub'])) {
            throw new RuntimeException('ID token has no subject');
        }
        return $claims;
    }

    /** @return array<string, mixed> */
    private function discover(): array
    {
        $provider = $this->httpJson(rtrim($this->config['issuer'], '/') . '/.well-known/openid-configuration');
        foreach (['issuer', 'authorization_endpoint', 'token_endpoint'] as $key) {
            if (empty($provider[$key]) || !is_string($provider[$key])) {
                throw new RuntimeException("OIDC discovery document has no {$key}");
            }
        }
        return $provider;
    }

    /**
     * GET a JSON document, or POST a form when $form is given.
     *
     * @param array<string, string>|null $form
     * @return array<string, mixed>
     */
    private function httpJson(string $url, ?array $form = null): array
    {
        $this->requireSecureUrl($url);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60, // the provider may depend on a slow LDAP server
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
        ]);
        if ($form !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($form));
        }
        $body   = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error  = curl_error($ch);
        curl_close($ch);

        if ($body === false) {
            throw new RuntimeException("Cannot reach {$url}: {$error}");
        }
        $data = json_decode($body, true);
        if ($status !== 200 || !is_array($data)) {
            $reason = is_array($data) && is_string($data['error'] ?? null) ? " ({$data['error']})" : '';
            throw new RuntimeException("Unexpected response from {$url}: HTTP {$status}{$reason}");
        }
        return $data;
    }

    /** Plain HTTP is accepted only towards this same machine (development). */
    private function requireSecureUrl(string $url): void
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host   = parse_url($url, PHP_URL_HOST);
        if ($scheme !== 'https' && !($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1'], true))) {
            throw new RuntimeException("OIDC provider URL must use https: {$url}");
        }
    }

    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.gc_maxlifetime', (string) self::SESSION_LIFETIME);
        session_name('certmanager_session');
        session_set_cookie_params([
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax', // also keeps other sites from sending authenticated POSTs
            'secure'   => str_starts_with($this->config['redirect_uri'] ?? '', 'https://'),
        ]);
        session_start();
    }

    /** Public URL of the frontend, i.e. the origin of the redirect URI. */
    private function appBaseUrl(): string
    {
        $parts = parse_url($this->config['redirect_uri']);
        $port  = isset($parts['port']) ? ":{$parts['port']}" : '';
        return "{$parts['scheme']}://{$parts['host']}{$port}/";
    }

    /** @param array<string, string> $params */
    private function appendQuery(string $url, array $params): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . http_build_query($params);
    }

    private function randomToken(): string
    {
        return $this->base64UrlEncode(random_bytes(32));
    }

    private function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
