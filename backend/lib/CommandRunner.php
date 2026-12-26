<?php

/**
 * Runs a service's post-install commands on this machine or on another one
 * over SSH, optionally through sudo.
 *
 * Scripts receive the certificate in a private temporary directory of the
 * machine they run on, removed afterwards:
 *   CERT_FILE      certificate + CA chain
 *   KEY_FILE       private key
 *   COMBINED_FILE  certificate + CA chain + private key
 *   CERT_DOMAIN    first domain of the service
 *
 * The script, the private key and the sudo password only travel through
 * stdin, so they never show up in a process list. Everything uses a single SSH
 * session, because each login can be slow (e.g. LDAP accounts).
 */
class CommandRunner
{
    /** Seconds for the TCP connection and handshake; authentication has no limit here. */
    private const CONNECT_TIMEOUT = 60;

    /** @param string $knownHostsFile Where the host keys of known servers are remembered. */
    public function __construct(private string $knownHostsFile)
    {
    }

    /**
     * @param array{cert: string, key: string, domain: string}          $material PEM contents.
     * @param array{host: string, user: string, password: string, sudo: bool} $target
     *        Without host the command runs here; "sudo" only matters with a host,
     *        locally a password always means sudo.
     * @return array{output: string, exit_code: int}
     */
    public function run(string $command, array $material, array $target): array
    {
        $command = trim(str_replace("\r\n", "\n", $command));
        if ($command === '') {
            return ['output' => '', 'exit_code' => 0];
        }

        $remote   = $target['host'] !== '';
        $user     = $target['user'];
        $sudo     = $remote ? $target['sudo'] : $target['password'] !== '';
        $sudoUser = !$remote && $user !== '' ? ' -u ' . escapeshellarg($user) : '';
        // A plain command is passed on as it is: sudoers rules may allow exactly that
        $plain    = !preg_match('/[^\w\s.,:=@%+\/-]|\n/', $command);

        if ($plain && !($remote && $sudo)) {
            $line  = ($sudo ? "sudo -S -p ''{$sudoUser} " : '') . "{$command} 2>&1";
            $stdin = $sudo ? $target['password'] . "\n" : '';
        } else {
            $script = $this->buildScript($command, $material);
            $line   = $this->buildLauncher(strlen($script), $sudo, $sudoUser);
            $stdin  = $target['password'] . "\n" . $script;
            if (!$sudo) {
                $stdin = "\n" . $script;
            }
        }

        if (!$remote) {
            return $this->execute(['sh', '-c', $line], $stdin);
        }
        $line = 'sh -c ' . escapeshellarg($line);
        $user = $user !== '' ? $user : 'root';
        $ssh  = $this->findSsh();
        if ($ssh !== null) {
            return $this->viaSsh($ssh, $line, $stdin, $target['host'], $user, $target['password']);
        }
        if (extension_loaded('ssh2')) {
            return $this->viaSsh2Extension($line, $stdin, $target['host'], $user, $target['password']);
        }
        return [
            'output'    => 'No SSH client found: install openssh-client (or the php-ssh2 extension) on the CertManager server.',
            'exit_code' => 127,
        ];
    }

    /** The user's script, preceded by what it needs. Takes its temporary directory as $1. */
    private function buildScript(string $command, array $material): string
    {
        $script = '';
        // Do not hand the private key to machines whose script has no use for it
        if (str_contains($command, '_FILE')) {
            $script .= "umask 077\n"
                . "cat >\"\$1/cert.pem\" <<'CERTMANAGER_EOF'\n{$material['cert']}CERTMANAGER_EOF\n"
                . "cat >\"\$1/key.pem\" <<'CERTMANAGER_EOF'\n{$material['key']}CERTMANAGER_EOF\n"
                . "cat \"\$1/cert.pem\" \"\$1/key.pem\" >\"\$1/combined.pem\"\n"
                . "export CERT_FILE=\"\$1/cert.pem\" KEY_FILE=\"\$1/key.pem\" COMBINED_FILE=\"\$1/combined.pem\"\n"
                . "umask 022\n";
        }
        $script .= 'export CERT_DOMAIN=' . escapeshellarg($material['domain']) . "\n";
        // -e: stop at the first error; -x: show which command is running
        return "{$script}set -ex\n{$command}\n";
    }

    /** Shell line that reads the password and the script from stdin and runs the script. */
    private function buildLauncher(int $scriptLength, bool $sudo, string $sudoUser): string
    {
        return 'umask 077; d=$(mktemp -d) || exit 1; '
            . 'trap \'rm -rf "$d"\' EXIT; trap \'exit 1\' HUP INT TERM; '
            . "IFS= read -r p; head -c {$scriptLength} >\"\$d/run\"; "
            . ($sudo
                ? "printf '%s\\n' \"\$p\" | sudo -S -p ''{$sudoUser} sh \"\$d/run\" \"\$d\" 2>&1"
                : 'sh "$d/run" "$d" </dev/null 2>&1');
    }

    private function viaSsh(string $ssh, string $line, string $stdin, string $host, string $user, string $password): array
    {
        $args = [
            $ssh, '-T',
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', "UserKnownHostsFile={$this->knownHostsFile}",
            '-o', 'LogLevel=ERROR',
            '-o', 'ConnectTimeout=' . self::CONNECT_TIMEOUT,
            '-o', 'ServerAliveInterval=15',
        ];
        if ($password === '') {
            return $this->execute([...$args, '-o', 'BatchMode=yes', '-l', $user, '--', $host, $line], $stdin);
        }

        // OpenSSH takes passwords only from a terminal or from an "askpass" program
        $askpass = tempnam(sys_get_temp_dir(), 'askpass_');
        file_put_contents($askpass, "#!/bin/sh\nprintf '%s\\n' \"\$CERTMANAGER_SSH_PASSWORD\"\n");
        chmod($askpass, 0700);
        array_push(
            $args,
            '-o', 'PreferredAuthentications=password,keyboard-interactive',
            '-o', 'NumberOfPasswordPrompts=1', // a wrong password must not lock the account
            '-l', $user, '--', $host, $line
        );
        try {
            return $this->execute($args, $stdin, [
                'CERTMANAGER_SSH_PASSWORD' => $password,
                'SSH_ASKPASS'              => $askpass,
                'SSH_ASKPASS_REQUIRE'      => 'force',
                'DISPLAY'                  => ':0',
            ]);
        } finally {
            unlink($askpass);
        }
    }

    private function viaSsh2Extension(string $line, string $stdin, string $host, string $user, string $password): array
    {
        $fail = fn(string $message) => ['output' => "SSH: {$message}", 'exit_code' => 1];

        ini_set('default_socket_timeout', (string) self::CONNECT_TIMEOUT);
        $connection = @ssh2_connect($host, 22);
        if ($connection === false) {
            return $fail("could not connect to {$host}");
        }
        $loggedIn = $password !== ''
            ? @ssh2_auth_password($connection, $user, $password)
            : @ssh2_auth_agent($connection, $user);
        if (!$loggedIn) {
            return $fail("authentication failed for {$user}@{$host}");
        }
        // ssh2 does not expose the exit code, so it is printed as the last line
        $stream = @ssh2_exec($connection, $line . '; echo "exit:$?"');
        if ($stream === false) {
            return $fail('failed to execute the remote command');
        }
        stream_set_blocking($stream, true);
        stream_set_timeout($stream, 3600);
        for ($sent = 0; $sent < strlen($stdin); $sent += $written) {
            $written = fwrite($stream, substr($stdin, $sent));
            if (!$written) {
                return $fail('connection lost while sending the script');
            }
        }
        $output = (string) stream_get_contents($stream);
        fclose($stream);

        $exitCode = preg_match('/exit:(\d+)\s*$/D', $output, $m) ? (int) $m[1] : 1;
        return ['output' => rtrim(preg_replace('/exit:\d+\s*$/D', '', $output)), 'exit_code' => $exitCode];
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env  Added to the current environment.
     */
    private function execute(array $args, string $stdin, array $env = []): array
    {
        $process = proc_open(
            $args,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            $env ? array_merge(getenv(), $env) : null
        );
        if (!is_resource($process)) {
            return ['output' => "Cannot start {$args[0]}", 'exit_code' => 127];
        }
        @fwrite($pipes[0], $stdin); // the command may legitimately end without reading it
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        return ['output' => rtrim($output), 'exit_code' => proc_close($process)];
    }

    private function findSsh(): ?string
    {
        foreach (['/usr/bin/ssh', '/bin/ssh', '/usr/local/bin/ssh'] as $path) {
            if (is_executable($path)) {
                return $path;
            }
        }
        return null;
    }
}
