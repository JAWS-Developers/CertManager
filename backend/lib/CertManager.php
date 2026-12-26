<?php

/**
 * Where the certificate of a service is written: the configured path(s) or, when
 * there is none, two files in the application's own data directory.
 *
 * @return array{0: string, 1: string} Certificate and key path; the same path twice
 *                                     when both go into a single file.
 */
function installPaths(array $service): array
{
    $certPath = $service['cert_path'] ?? '';
    if ($certPath === '') {
        $dir = CERTS_DIR . $service['id'];
        return ["{$dir}/cert.pem", "{$dir}/key.pem"];
    }
    return [$certPath, !empty($service['split_files']) ? ($service['key_path'] ?? '') : $certPath];
}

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
     * Read back the installed certificate, whether it is in one file or two.
     *
     * @return array{cert: string, key: string} Certificate chain and private key.
     */
    public function readInstalled(string $certFilePath, string $keyFilePath): array
    {
        $pem = '';
        foreach (array_unique([$certFilePath, $keyFilePath]) as $path) {
            $content = @file_get_contents($path);
            if ($content === false) {
                throw new RuntimeException("Cannot read {$path}. Install the certificate first.");
            }
            $pem .= $content . "\n";
        }
        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $certs);
        preg_match('/-----BEGIN ([A-Z ]*PRIVATE KEY)-----.+?-----END \1-----/s', $pem, $key);
        if (!$certs[0] || !$key) {
            throw new RuntimeException("No certificate and private key found in {$certFilePath}");
        }
        return ['cert' => implode("\n", $certs[0]) . "\n", 'key' => $key[0] . "\n"];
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
