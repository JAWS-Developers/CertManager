# CertManager

A web application for managing SSL/TLS certificates via the [ZeroSSL](https://zerossl.com) API.

![CertManager Dashboard](https://github.com/user-attachments/assets/81ea4bcd-fa49-436c-9b65-381bcb4cce5a)

## Features

- **Service Management** – Create and manage services, each associated with one or more domains and a certificate path.
- **Automatic Certificate Issuance** – Generates a CSR, requests a 90-day certificate from ZeroSSL, handles domain verification (HTTP file or email), downloads the certificate, and installs it automatically.
- **One-click Renewal** – Before expiry, click *Renew* to replace the old certificate with a fresh one.
- **Self-signed Certificates** – Created locally for domains and IP addresses, without ZeroSSL.
- **Certificate Download** – Button and login-free link to download the public certificate (never the key), e.g. to trust a self-signed one on a computer.
- **Post-install Commands** – After installation, one or more commands (or a whole shell script) are executed, e.g. `systemctl restart nginx`. They may restart the web server that serves CertManager itself: the page waits for it to come back.
- **OIDC Login** – Optional single sign-on through any OpenID Connect provider, e.g. authentik.
- **Dashboard** – Overview of all services with certificate status, expiry countdown, and quick-action links.
- **Settings** – Store your ZeroSSL API key securely in the backend.

## Architecture

| Layer | Technology |
|-------|-----------|
| Frontend | React 19 + TypeScript + Vite |
| Backend API | PHP (local JSON storage) |
| Certificate Authority | ZeroSSL REST API v2 |

### Directory Structure

```
├── backend/              # PHP backend
│   ├── api/
│   │   ├── services.php  # Services CRUD API
│   │   ├── cert.php      # Certificate operations (request/verify/install/renew)
│   │   └── settings.php  # ZeroSSL API key management
│   ├── lib/
│   │   ├── Services.php      # JSON-backed service store
│   │   ├── ZeroSSL.php       # ZeroSSL REST API client
│   │   └── CertManager.php   # CSR generation, cert installation, command execution
│   └── data/
│       ├── services.json     # Services data store
│       └── settings.json     # App settings (ZeroSSL API key)
└── src/                  # React frontend
    ├── screens/
    │   ├── home/             # Dashboard
    │   ├── services/         # Services list, form, and detail (cert workflow)
    │   └── settings/         # ZeroSSL API key configuration
    ├── components/           # Layout, Modal, StatusBadge, DomainsInput
    ├── api/                  # TypeScript API wrappers
    └── types/                # TypeScript types
```

## Getting Started

### Prerequisites

- **PHP 8.0+** with `openssl` and `curl` extensions enabled
- **Node.js 18+**
- A free [ZeroSSL account](https://app.zerossl.com/signup) and API access key

### Development Setup

1. **Install frontend dependencies:**
   ```bash
   npm install
   ```

2. **Start the PHP backend** (in a separate terminal):
   ```bash
   php -S localhost:8000 -t backend/api
   ```

3. **Start the frontend dev server:**
   ```bash
   npm run dev
   ```
   The Vite dev server proxies all `/api/*` requests to the PHP backend at `http://localhost:8000`.

4. Open [http://localhost:5173](http://localhost:5173) and go to **Settings** to add your ZeroSSL API key.

### Production Deployment

1. Build the frontend:
   ```bash
   npm run build
   ```

2. Configure your web server (Apache/Nginx) to:
   - Serve the `dist/` directory for all non-API requests
   - Proxy `/api/*` to the PHP backend (i.e. map `/api` to `backend/api/`; do not expose the rest of `backend/`)

3. Ensure the PHP process has write access to `backend/data/` and the certificate directories.

## Login with authentik (OIDC)

1. In authentik, create an **OAuth2/OpenID Provider** and an application that uses it:
   - Client type: **Confidential**
   - Redirect URI (strict): `https://<certmanager-host>/api/auth.php`
   - If you want to return to CertManager after signing out, also allow `https://<certmanager-host>/` as a post-logout redirect URI
   - Scopes: `openid`, `profile`, `email`, with *Include claims in id_token* enabled
2. Bind to the application the users or groups that may use CertManager. **Without a binding, every authentik user can sign in.**
3. Copy `backend/config.local.example.php` to `backend/config.local.php` and fill it in, or set the environment variables `OIDC_ISSUER`, `OIDC_CLIENT_ID`, `OIDC_CLIENT_SECRET` and `OIDC_REDIRECT_URI`. The issuer is the *OpenID Configuration Issuer* shown by authentik, e.g. `https://authentik.example.com/application/o/certmanager/`.

With none of these set, login is disabled and anyone who can reach the app can use it. With only some of them set, the API refuses every request. Sessions last 8 hours. For development, use `http://localhost:5173/api/auth.php` as the redirect URI.

## Post-install Commands

Pick a template (nginx, nginx in Docker, Apache, HAProxy, mailcow, Postfix + Dovecot) and adjust its paths, or choose **Custom** and write a command or a multi-line `sh` script. Execution stops at the first failing command. These variables are available on the machine where the script runs:

| Variable | Value |
|----------|-------|
| `CERT_FILE` | Certificate and CA chain |
| `KEY_FILE` | Private key |
| `COMBINED_FILE` | Certificate, chain and key in one file |
| `CERT_DOMAIN` | First domain of the service |

The files are temporary copies, removed when the script ends: copy them to their destination. If the certificate path of the service is empty, CertManager keeps its own copy in `backend/data/certs/<service id>/`.

### Another server (SSH)

Set the SSH host and the credentials: certificate and script are sent in a single SSH session, so slow logins such as LDAP are waited for only once. Tick *Run as root with sudo* if the user cannot write to the destination or use Docker. Requirements:

- `openssh-client` on the CertManager server (in its container, if it runs in Docker), or the `php-ssh2` extension.
- The host key is remembered in `backend/data/known_hosts` on first connection. If that server is reinstalled, delete its line there.
- The password is stored unencrypted in `backend/data/services.json`: use a dedicated account.

### This server

PHP usually runs as `www-data`, which has no password for `sudo`. Either set the SSH host to `localhost` with an account that may use sudo, or put the commands in a script owned by root, allow only that script in sudoers (`www-data ALL=(root) NOPASSWD: /usr/local/sbin/my-script`) and use `sudo /usr/local/sbin/my-script` as custom command. In that case the variables above are not passed on: use fixed paths.

### mailcow

Use the *mailcow* template. Set `SKIP_LETS_ENCRYPT=y` in `mailcow.conf` and run `docker compose up -d` in the mailcow directory, or mailcow may replace the certificate.

## Certificate Workflow

1. **Create a Service** – Set the service name, domains, certificate directory path, verification method, and post-install commands.
2. **Request Certificate** – CertManager generates a private key and CSR, then calls ZeroSSL to initiate the certificate request.
3. **Verify Domain** – For HTTP verification, the validation file is automatically created in your webroot. For email, ZeroSSL sends a link to one mailbox per domain, by default `webmaster@<primary domain>` of each domain. All these mailboxes must be delivered or forwarded to the inbox configured in Settings.
4. **Install** – Once issued, downloads the certificate, creates `fullchain.pem` (cert + CA bundle) and `privkey.key`, places them at the configured path, and executes the post-install commands.
5. **Renew** – When notified by ZeroSSL that a certificate is expiring, click *Renew* to issue a fresh certificate and reinstall automatically.

## Security Notes

- The ZeroSSL API key is stored in `backend/data/settings.json` — ensure this file is not web-accessible.
- The PHP backend uses `exec()` to run the post-install commands; only deploy on trusted infrastructure.
- Private keys are stored in `backend/data/services.json` in the interim; restrict access to this file (`chmod 600`).
