<?php

class CertManager
{
    /**
     * Generate a 2048-bit RSA private key and return it as a PEM string.
     */
    public function generatePrivateKey(): string
    {
        $privKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($privKey === false) {
            throw new RuntimeException('Failed to generate private key: ' . openssl_error_string());
        }
        openssl_pkey_export($privKey, $pem);
        return $pem;
    }

    /**
     * Generate a Certificate Signing Request (CSR) for the given domains.
     *
     * @param string $privateKeyPem PEM-encoded private key.
     * @param array  $domains       List of domain names (first is used as CN).
     * @return string PEM-encoded CSR.
     */
    public function generateCSR(string $privateKeyPem, array $domains): string
    {
        if (empty($domains)) {
            throw new InvalidArgumentException('At least one domain is required');
        }

        $primaryDomain = $domains[0];

        $dn = [
            'commonName'         => $primaryDomain,
            'organizationName'   => 'CertManager',
            'countryName'        => 'US',
        ];

        $privKey = openssl_pkey_get_private($privateKeyPem);
        if ($privKey === false) {
            throw new RuntimeException('Invalid private key');
        }

        // Build SAN config for multiple domains
        $sanList = implode(',', array_map(fn($d) => "DNS:{$d}", $domains));
        $configPath = $this->buildOpenSSLConfig($sanList);

        $csrOptions = [];
        if ($configPath) {
            $csrOptions['config'] = $configPath;
        }

        $csr = openssl_csr_new($dn, $privKey, $csrOptions);
        if ($csr === false) {
            $this->cleanupTmpConfig($configPath);
            throw new RuntimeException('Failed to generate CSR: ' . openssl_error_string());
        }

        openssl_csr_export($csr, $csrPem);
        $this->cleanupTmpConfig($configPath);
        return $csrPem;
    }

    /**
     * Create a self-signed certificate for the given host names / IP addresses.
     *
     * @param list<string> $names First one is used as CN, all of them as SAN.
     * @return array{certificate: string, private_key: string, expires: string}
     */
    public function generateSelfSigned(array $names, int $days): array
    {
        $san = [];
        foreach ($names as $name) {
            if (filter_var($name, FILTER_VALIDATE_IP)) {
                $san[] = "IP:{$name}";
            } elseif (preg_match('/^(\*\.)?[a-z0-9_]([a-z0-9_.-]*[a-z0-9])?$/iD', $name)) {
                $san[] = "DNS:{$name}";
            } else {
                throw new InvalidArgumentException("Invalid domain or IP address: {$name}");
            }
        }
        if (!$san) {
            throw new InvalidArgumentException('At least one domain is required');
        }

        $privateKey = $this->generatePrivateKey();
        $configPath = tempnam(sys_get_temp_dir(), 'openssl_');
        file_put_contents($configPath, implode("\n", [
            '[req]',
            'distinguished_name = dn',
            'prompt = no',
            '[dn]',
            '[v3_self_signed]',
            'basicConstraints = critical, CA:FALSE',
            'keyUsage = critical, digitalSignature, keyEncipherment',
            'extendedKeyUsage = serverAuth',
            'subjectKeyIdentifier = hash',
            'subjectAltName = ' . implode(',', $san),
            '',
        ]));

        try {
            $options = ['config' => $configPath, 'digest_alg' => 'sha256', 'x509_extensions' => 'v3_self_signed'];
            // The CN field is limited to 64 characters; clients only look at the SAN
            $csr  = openssl_csr_new(['commonName' => substr($names[0], 0, 64)], $privateKey, $options);
            $cert = $csr ? openssl_csr_sign($csr, null, $privateKey, $days, $options, random_int(1, PHP_INT_MAX)) : false;
            if (!$cert || !openssl_x509_export($cert, $pem)) {
                throw new RuntimeException('Failed to create self-signed certificate: ' . openssl_error_string());
            }
        } finally {
            unlink($configPath);
        }

        return [
            'certificate' => $pem,
            'private_key' => $privateKey,
            'expires'     => date('Y-m-d H:i:s', openssl_x509_parse($pem)['validTo_time_t']),
        ];
    }

    /**
     * Write a single combined PEM certificate file to the given file path.
     *
     * The file contains, in order:
     *   1. The leaf certificate
     *   2. The CA bundle / intermediate chain
     *   3. The private key
     *
     * This all-in-one format is accepted by nginx, Apache, HAProxy and most
     * other servers.  The file is created with mode 0600 because it contains
     * the private key.  The parent directory is created automatically if it
     * does not already exist.
     *
     * @param string $certPem        Leaf certificate PEM.
     * @param string $caBundlePem    CA bundle PEM.
     * @param string $privateKeyPem  Private key PEM.
     * @param string $certFilePath   Full path to the target file
     *                               (e.g. /etc/nginx/ssl/mysite.pem).
     */
    public function installCertificate(
        string $certPem,
        string $caBundlePem,
        string $privateKeyPem,
        string $certFilePath
    ): void {
        $dir = dirname($certFilePath);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0755, true)) {
                throw new RuntimeException("Cannot create directory: {$dir}");
            }
        }

        $combined = implode("\n\n", array_filter(array_map('rtrim', [$certPem, $caBundlePem, $privateKeyPem]))) . "\n";

        $this->writeFile($certFilePath, $combined, 0600);
    }

    /**
     * Write the certificate to two separate files: a fullchain file
     * (leaf certificate + CA bundle concatenated) and a private key file.
     *
     * This is the "split files" mode where the server reads the chain from one
     * file and the key from another (e.g. nginx `ssl_certificate` /
     * `ssl_certificate_key`).
     *
     * @param string $certPem        Leaf certificate PEM.
     * @param string $caBundlePem    CA bundle PEM.
     * @param string $privateKeyPem  Private key PEM.
     * @param string $certFilePath   Full path for the fullchain file (cert + CA).
     * @param string $keyFilePath    Full path for the private key (written 0600).
     */
    public function installCertificateSplit(
        string $certPem,
        string $caBundlePem,
        string $privateKeyPem,
        string $certFilePath,
        string $keyFilePath
    ): void {
        foreach ([$certFilePath, $keyFilePath] as $path) {
            $dir = dirname($path);
            if (!is_dir($dir)) {
                if (!mkdir($dir, 0755, true)) {
                    throw new RuntimeException("Cannot create directory: {$dir}");
                }
            }
        }

        $fullchain = implode("\n\n", array_filter(array_map('rtrim', [$certPem, $caBundlePem]))) . "\n";
        $this->writeFile($certFilePath, $fullchain, 0644);
        $this->writeFile($keyFilePath,  rtrim($privateKeyPem) . "\n", 0600);
    }

    /**
     * Create the HTTP file-based validation file at the web root.
     *
     * ZeroSSL expects: http://{domain}/.well-known/pki-validation/{filename}
     *
     * @param string $webrootPath       The document root of the web server.
     * @param string $validationFilename The filename provided by ZeroSSL.
     * @param string $validationContent  The content provided by ZeroSSL.
     */
    public function createValidationFile(
        string $webrootPath,
        string $validationFilename,
        string $validationContent
    ): void {
        $validationDir = rtrim($webrootPath, '/') . '/.well-known/pki-validation';
        if (!is_dir($validationDir)) {
            if (!mkdir($validationDir, 0755, true)) {
                throw new RuntimeException("Cannot create validation directory: {$validationDir}");
            }
        }
        $this->writeFile("{$validationDir}/{$validationFilename}", $validationContent, 0644);
    }

    /**
     * Remove the HTTP validation file after certificate issuance.
     */
    public function removeValidationFile(string $webrootPath, string $validationFilename): void
    {
        $filePath = rtrim($webrootPath, '/') . '/.well-known/pki-validation/' . $validationFilename;
        if (file_exists($filePath)) {
            unlink($filePath);
        }
    }

    /**
     * Execute a command, or a whole multi-line shell script, and return its
     * output and exit code. Scripts stop at the first failing command.
     *
     * Execution modes (first match wins):
     *   1. SSH  — $sshHost is set: connects to the remote host and runs the
     *             command.  Authentication order:
     *             a) PHP ssh2 extension (password or key-based) — no external binary needed.
     *             b) sshpass binary (searched in common paths) + openssh client.
     *             c) Plain openssh client (key / agent — only when no password given).
     *   2. Sudo — $sshHost is empty but $sshPassword is set: runs the command
     *             locally via "sudo -S", feeding the password through a pipe.
     *   3. Local — no credentials: runs as the current PHP process user.
     *
     * @param string $command      Shell command to execute.
     * @param string $sshHost      Remote host (or empty for local execution).
     * @param string $sshUser      SSH / sudo username (defaults to "root" for SSH).
     * @param string $sshPassword  Password for SSH or sudo (leave empty for key-based SSH).
     * @param array<string, string> $env Variables made available to the script.
     * @return array{output: string, exit_code: int}
     */
    public function executeCommand(
        string $command,
        string $sshHost = '',
        string $sshUser = '',
        string $sshPassword = '',
        array $env = []
    ): array {
        if (empty(trim($command))) {
            return ['output' => '', 'exit_code' => 0];
        }
        $command = $this->prepareCommand($command, $env);

        if (!empty($sshHost)) {
            return $this->executeViaSsh($command, $sshHost, $sshUser, $sshPassword);
        }

        if (!empty($sshPassword)) {
            return $this->executeViaSudo($command, $sshUser, $sshPassword);
        }

        // ── Local execution as current user ───────────────────────────────
        $out      = [];
        $exitCode = 0;
        exec($command . ' 2>&1', $out, $exitCode);
        return ['output' => implode("\n", $out), 'exit_code' => $exitCode];
    }

    // ------------------------------------------------------------------
    // Private SSH / sudo helpers
    // ------------------------------------------------------------------

    /**
     * Turn anything that needs a shell into a single `sh -c` call, so that a
     * script behaves the same locally, under sudo and over SSH.
     *
     * A plain command is left alone: sudoers rules may allow exactly that command.
     *
     * @param array<string, string> $env
     */
    private function prepareCommand(string $command, array $env): string
    {
        $command = trim(str_replace("\r\n", "\n", $command));
        if (!preg_match('/[^\w\s.,:=@%+\/-]|\n/', $command)) {
            return $command;
        }
        $exports = '';
        foreach ($env as $name => $value) {
            $exports .= "export {$name}=" . escapeshellarg($value) . "\n";
        }
        // -e: stop at the first error; -x: show which command is running
        return 'sh -c ' . escapeshellarg("{$exports}set -ex\n{$command}");
    }

    /**
     * Run a command on a remote host via SSH.
     *
     * Tries (in order):
     *   1. PHP ssh2 extension — no external binary required.
     *   2. sshpass + ssh      — searched in common PATH locations.
     *   3. Plain ssh          — usable when no password is required (key/agent auth).
     *
     * @return array{output: string, exit_code: int}
     */
    private function executeViaSsh(
        string $command,
        string $host,
        string $user,
        string $password
    ): array {
        $user = !empty($user) ? $user : 'root';

        // ── Strategy 1: PHP ssh2 extension ────────────────────────────────
        if (extension_loaded('ssh2')) {
            return $this->executeViaSsh2Extension($command, $host, $user, $password);
        }

        // ── Strategy 2: sshpass binary ────────────────────────────────────
        if (!empty($password)) {
            $sshpass = $this->findBinary('sshpass');
            if ($sshpass !== null) {
                $ssh = $this->findBinary('ssh') ?? 'ssh';
                $sshCmd = $ssh
                    . ' -o StrictHostKeyChecking=no'
                    . ' -o UserKnownHostsFile=/dev/null'
                    . ' -o LogLevel=ERROR'
                    . ' -o ConnectTimeout=10 '
                    . escapeshellarg("{$user}@{$host}") . ' '
                    . escapeshellarg($command);
                $fullCmd = $sshpass . ' -p ' . escapeshellarg($password) . ' ' . $sshCmd . ' 2>&1';
                $out      = [];
                $exitCode = 0;
                exec($fullCmd, $out, $exitCode);
                return ['output' => implode("\n", $out), 'exit_code' => $exitCode];
            }

            // sshpass not found and password was supplied — abort with a clear message
            return [
                'output'    => 'SSH with password requires either the PHP ssh2 extension'
                             . ' (php-ssh2) or the sshpass utility to be installed on the server.',
                'exit_code' => 127,
            ];
        }

        // ── Strategy 3: plain ssh (key / agent-based) ─────────────────────
        $ssh = $this->findBinary('ssh') ?? 'ssh';
        $fullCmd = $ssh
            . ' -o StrictHostKeyChecking=no'
            . ' -o UserKnownHostsFile=/dev/null'
            . ' -o LogLevel=ERROR'
            . ' -o ConnectTimeout=10 '
            . escapeshellarg("{$user}@{$host}") . ' '
            . escapeshellarg($command) . ' 2>&1';
        $out      = [];
        $exitCode = 0;
        exec($fullCmd, $out, $exitCode);
        return ['output' => implode("\n", $out), 'exit_code' => $exitCode];
    }

    /**
     * Use PHP's ssh2 extension to run a command on a remote host.
     *
     * @return array{output: string, exit_code: int}
     */
    private function executeViaSsh2Extension(
        string $command,
        string $host,
        string $user,
        string $password
    ): array {
        $conn = @ssh2_connect($host, 22);
        if ($conn === false) {
            return ['output' => "SSH: Could not connect to {$host}", 'exit_code' => 1];
        }

        if (!empty($password)) {
            if (!@ssh2_auth_password($conn, $user, $password)) {
                return ['output' => "SSH: Password authentication failed for {$user}@{$host}", 'exit_code' => 1];
            }
        } elseif (!@ssh2_auth_agent($conn, $user)) {
            return ['output' => "SSH: Agent/key authentication failed for {$user}@{$host}", 'exit_code' => 1];
        }

        $stream = @ssh2_exec($conn, $command . ' 2>&1; echo "exit:$?"');
        if ($stream === false) {
            return ['output' => 'SSH: Failed to execute remote command', 'exit_code' => 1];
        }

        stream_set_blocking($stream, true);
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        // ssh2 does not expose the exit code, so it is printed as the last line
        $exitCode = preg_match('/exit:(\d+)\s*$/D', $output, $m) ? (int) $m[1] : 1;
        return ['output' => rtrim(preg_replace('/exit:\d+\s*$/D', '', $output)), 'exit_code' => $exitCode];
    }

    /**
     * Run a command locally via sudo, feeding the password through a pipe.
     *
     * Uses proc_open so the password goes directly to sudo's stdin without
     * being visible in the process list (avoids "echo pass | sudo").
     *
     * @return array{output: string, exit_code: int}
     */
    private function executeViaSudo(string $command, string $user, string $password): array
    {
        $sudoUser = !empty($user) ? ' -u ' . escapeshellarg($user) : '';
        $fullCmd  = 'sudo -S' . $sudoUser . ' ' . $command . ' 2>&1';

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $proc = @proc_open($fullCmd, $descriptors, $pipes);
        if (!is_resource($proc)) {
            return ['output' => 'Failed to start sudo process', 'exit_code' => 1];
        }

        fwrite($pipes[0], $password . "\n");
        fclose($pipes[0]);

        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);

        $exitCode = proc_close($proc);

        $combined = rtrim($stdout . ($stderr ? "\n" . $stderr : ''));
        return ['output' => $combined, 'exit_code' => $exitCode];
    }

    /**
     * Find the full path of a system binary by checking common directories
     * and then falling back to `which`.
     */
    private function findBinary(string $name): ?string
    {
        $candidates = [
            "/usr/bin/{$name}",
            "/bin/{$name}",
            "/usr/local/bin/{$name}",
            "/usr/sbin/{$name}",
        ];
        foreach ($candidates as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        // `which` fallback
        $found = trim((string) shell_exec('which ' . escapeshellarg($name) . ' 2>/dev/null'));
        return ($found !== '' && is_executable($found)) ? $found : null;
    }

    // ------------------------------------------------------------------
    // Private helpers
    // ------------------------------------------------------------------

    private function writeFile(string $path, string $content, int $mode): void
    {
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException("Cannot write file: {$path}");
        }
        chmod($path, $mode);
    }

    private function buildOpenSSLConfig(string $sanList): ?string
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'openssl_');
        if ($tmpFile === false) {
            return null;
        }
        $config = <<<EOT
[req]
distinguished_name = req_distinguished_name
req_extensions = v3_req
prompt = no

[req_distinguished_name]

[v3_req]
subjectAltName = {$sanList}
EOT;
        file_put_contents($tmpFile, $config);
        return $tmpFile;
    }

    private function cleanupTmpConfig(?string $path): void
    {
        if ($path && file_exists($path)) {
            unlink($path);
        }
    }
}
