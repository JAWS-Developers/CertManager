/**
 * Ready-made post-install scripts.
 *
 * Only the resulting script is saved with the service: its first lines assign
 * the parameters (NAME='value'), the rest is the template body. That is enough
 * to recognise the template again when the service is edited.
 */
export interface CommandTemplate {
  id: string;
  label: string;
  description: string;
  params: { name: string; label: string; value: string }[];
  body: string;
}

const COPY_CERT_AND_KEY = `install -D -m 644 "$CERT_FILE" "$CERT_DEST"
install -D -m 600 "$KEY_FILE" "$KEY_DEST"`;

const certAndKey = (cert: string, key: string) => [
  { name: 'CERT_DEST', label: 'Certificate destination', value: cert },
  { name: 'KEY_DEST', label: 'Private key destination', value: key },
];

export const COMMAND_TEMPLATES: CommandTemplate[] = [
  {
    id: 'nginx',
    label: 'nginx',
    description: 'Copies the files, checks the configuration and reloads nginx.',
    params: certAndKey('/etc/nginx/ssl/cert.pem', '/etc/nginx/ssl/key.pem'),
    body: `${COPY_CERT_AND_KEY}
nginx -t
systemctl reload nginx`,
  },
  {
    id: 'nginx-docker',
    label: 'nginx (Docker)',
    description: 'Copies the files on the host and reloads nginx inside its container.',
    params: [
      ...certAndKey('/opt/nginx/ssl/cert.pem', '/opt/nginx/ssl/key.pem'),
      { name: 'CONTAINER', label: 'Container name', value: 'nginx' },
    ],
    body: `${COPY_CERT_AND_KEY}
docker exec "$CONTAINER" nginx -t
docker exec "$CONTAINER" nginx -s reload`,
  },
  {
    id: 'apache',
    label: 'Apache',
    description: 'Copies the files, checks the configuration and reloads Apache.',
    params: [
      ...certAndKey('/etc/apache2/ssl/cert.pem', '/etc/apache2/ssl/key.pem'),
      { name: 'SERVICE', label: 'System service (apache2 or httpd)', value: 'apache2' },
    ],
    body: `${COPY_CERT_AND_KEY}
apachectl configtest
systemctl reload "$SERVICE"`,
  },
  {
    id: 'haproxy',
    label: 'HAProxy',
    description: 'Copies a single file with certificate and key, then reloads HAProxy.',
    params: [
      { name: 'PEM_DEST', label: 'Combined file destination', value: '/etc/haproxy/certs/site.pem' },
      { name: 'CONFIG', label: 'HAProxy configuration', value: '/etc/haproxy/haproxy.cfg' },
    ],
    body: `install -D -m 600 "$COMBINED_FILE" "$PEM_DEST"
haproxy -c -f "$CONFIG"
systemctl reload haproxy`,
  },
  {
    id: 'mailcow',
    label: 'mailcow (Docker)',
    description: 'Copies the files into mailcow and restarts Postfix, Dovecot and nginx.',
    params: [{ name: 'MAILCOW_DIR', label: 'mailcow folder', value: '/opt/mailcow-dockerized' }],
    body: `cd "$MAILCOW_DIR/data/assets/ssl"
grep -q '^SKIP_LETS_ENCRYPT=y' "$MAILCOW_DIR/mailcow.conf" || echo "WARNING: set SKIP_LETS_ENCRYPT=y in mailcow.conf, or mailcow may replace this certificate"
install -m 644 "$CERT_FILE" cert.pem
install -m 600 "$KEY_FILE" key.pem
docker restart $(docker ps -qaf name=postfix-mailcow) $(docker ps -qaf name=dovecot-mailcow) $(docker ps -qaf name=nginx-mailcow)`,
  },
  {
    id: 'postfix-dovecot',
    label: 'Postfix + Dovecot',
    description: 'Copies the files and reloads both mail services.',
    params: certAndKey('/etc/ssl/mail/cert.pem', '/etc/ssl/mail/key.pem'),
    body: `${COPY_CERT_AND_KEY}
systemctl reload postfix
systemctl reload dovecot`,
  },
];

export type ParamValues = Record<string, string>;

export function defaultParams(template: CommandTemplate): ParamValues {
  return Object.fromEntries(template.params.map((p) => [p.name, p.value]));
}

export function renderTemplate(template: CommandTemplate, values: ParamValues): string {
  const assignments = template.params.map((p) => {
    // Quotes and newlines would end the shell string
    const value = (values[p.name] ?? '').replace(/['\r\n]/g, '');
    return `${p.name}='${value}'`;
  });
  return [...assignments, template.body].join('\n');
}

/** Find the template a script was made from; null when it was written or changed by hand. */
export function parseTemplate(script: string): { template: CommandTemplate; values: ParamValues } | null {
  const lines = script.split('\n');
  for (const template of COMMAND_TEMPLATES) {
    const values: ParamValues = {};
    template.params.forEach((p, i) => {
      const prefix = `${p.name}='`;
      const line = lines[i] ?? '';
      if (line.startsWith(prefix)) values[p.name] = line.slice(prefix.length, -1);
    });
    if (renderTemplate(template, values) === script) return { template, values };
  }
  return null;
}
