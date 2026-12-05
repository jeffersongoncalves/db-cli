<?php

namespace App\Services;

use App\DTOs\Connection;
use App\Exceptions\SshTunnelException;
use Symfony\Component\Process\Process;

class SshTunnelService
{
    private const CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * Opens a local port forward to $connection's real host:port through its
     * SSH config, using the system `ssh` client. The tunnel process is kept
     * alive for the lifetime of the script and stopped on shutdown.
     *
     * @return int the local port PDO should connect to instead
     */
    public function open(Connection $connection): int
    {
        // Resolved on every connect: a container's IP changes whenever it is recreated.
        $targetHost = $connection->dockerContainer !== null
            ? $this->resolveContainerIp($connection)
            : null;

        $localPort = $this->freeLocalPort();

        $process = new Process($this->command($connection, $localPort, $targetHost));
        $process->setTimeout(null);
        $process->start();

        register_shutdown_function(static function () use ($process): void {
            if ($process->isRunning()) {
                $process->stop();
            }
        });

        $this->waitUntilOpen($process, $localPort, $connection->name);

        return $localPort;
    }

    /**
     * Builds the `ssh -L ...` argv for forwarding $localPort to the
     * connection's real host:port (or $targetHost:port) through its SSH bastion.
     *
     * @return list<string>
     */
    public function command(Connection $connection, int $localPort, ?string $targetHost = null): array
    {
        $host = $targetHost ?? $connection->host;

        return [
            'ssh', '-N',
            '-L', "{$localPort}:{$host}:{$connection->port}",
            '-p', (string) ($connection->sshPort ?? 22),
            '-o', 'StrictHostKeyChecking=accept-new',
            '-o', 'ExitOnForwardFailure=yes',
            ...$this->destination($connection),
        ];
    }

    /**
     * Builds the `ssh ... docker inspect` argv that prints the connection's
     * Docker container networks on the SSH host as space separated
     * `network=ip` pairs. The container is matched by exact name, else by
     * name prefix (a swarm task is `<stack>_<service>.<slot>.<task-id>`), and
     * its docker_gwbridge IP is added, since swarm overlay IPs are not
     * reachable from the host.
     *
     * @return list<string>
     */
    public function dockerInspectCommand(Connection $connection): array
    {
        // ssh joins the remote argv into one string for the remote POSIX shell,
        // so quote for that shell (escapeshellarg() targets the local one).
        $quote = static fn (string $value): string => "'".str_replace("'", "'\\''", $value)."'";
        $name = (string) $connection->dockerContainer;

        $script = implode('; ', [
            "c=\$(docker container inspect -f '{{.Id}}' {$quote($name)} 2>/dev/null || docker ps -q --no-trunc -f {$quote('name=^/?'.preg_quote($name))} | head -n 1)",
            '[ -n "$c" ] || { echo '.$quote("No such container: {$name}").' >&2; exit 1; }',
            "docker container inspect -f '{{range \$k, \$v := .NetworkSettings.Networks}}{{\$k}}={{\$v.IPAddress}} {{end}}' \"\$c\"",
            'docker network inspect -f "{{with index .Containers \"$c\"}}docker_gwbridge={{.IPv4Address}}{{end}}" docker_gwbridge 2>/dev/null || true',
        ]);

        return [
            'ssh',
            '-p', (string) ($connection->sshPort ?? 22),
            '-o', 'StrictHostKeyChecking=accept-new',
            ...$this->destination($connection),
            $script,
        ];
    }

    /**
     * Picks the host-reachable IP from dockerInspectCommand() output:
     * docker_gwbridge when present (swarm), else the first network's IP.
     */
    public function pickContainerIp(string $output): ?string
    {
        $ips = [];

        foreach (preg_split('/\s+/', trim($output), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $pair) {
            [$network, $ip] = array_pad(explode('=', $pair, 2), 2, '');
            $ip = strtok($ip, '/'); // network inspect prints CIDR (172.18.0.5/16)

            if ($ip !== false) {
                $ips[$network] ??= $ip;
            }
        }

        return $ips['docker_gwbridge'] ?? (array_values($ips)[0] ?? null);
    }

    // ponytail: no gwbridge → first network's IP wins; add a docker_network option if that picks the wrong one.
    private function resolveContainerIp(Connection $connection): string
    {
        $process = new Process($this->dockerInspectCommand($connection));
        $process->setTimeout(self::CONNECT_TIMEOUT_SECONDS * 2);
        $process->run();

        $ip = $this->pickContainerIp($process->getOutput());

        if (! $process->isSuccessful() || $ip === null) {
            throw SshTunnelException::containerUnresolved(
                (string) $connection->dockerContainer,
                (string) $connection->sshHost,
                $process->getErrorOutput(),
            );
        }

        return $ip;
    }

    /**
     * @return list<string>
     */
    private function destination(Connection $connection): array
    {
        $command = [];

        if ($connection->sshPrivateKey !== null) {
            $command[] = '-i';
            $command[] = $connection->sshPrivateKey;
        }

        $command[] = $connection->sshUsername !== null
            ? "{$connection->sshUsername}@{$connection->sshHost}"
            : (string) $connection->sshHost;

        return $command;
    }

    // ponytail: bind-then-close to find a free port; a rival process could grab it
    // before ssh binds. Upgrade to a retry loop if this ever proves flaky in practice.
    private function freeLocalPort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($socket === false) {
            throw new SshTunnelException("Could not allocate a local port for the SSH tunnel: {$errstr}");
        }

        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function waitUntilOpen(Process $process, int $localPort, string $connectionName): void
    {
        $deadline = microtime(true) + self::CONNECT_TIMEOUT_SECONDS;

        while (microtime(true) < $deadline) {
            if (! $process->isRunning()) {
                throw SshTunnelException::failed($connectionName, $process->getErrorOutput());
            }

            $socket = @fsockopen('127.0.0.1', $localPort, $errno, $errstr, 0.2);

            if ($socket !== false) {
                fclose($socket);

                return;
            }

            usleep(100_000);
        }

        $process->stop();

        throw SshTunnelException::timedOut($connectionName);
    }
}
