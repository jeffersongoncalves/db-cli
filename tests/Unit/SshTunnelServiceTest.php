<?php

use App\DTOs\Connection;
use App\Exceptions\SshTunnelException;
use App\Services\SshTunnelService;
use Symfony\Component\Process\Process;

it('builds an ssh -L command with a private key and username', function () {
    $connection = new Connection(
        name: 'alfa',
        driver: 'mysql',
        host: 'db.internal',
        port: 3306,
        sshHost: 'bastion.example.com',
        sshPort: 2222,
        sshUsername: 'deploy',
        sshPrivateKey: '/home/me/.ssh/id_ed25519',
    );

    $command = (new SshTunnelService)->command($connection, 54321);

    expect($command)->toBe([
        'ssh', '-N',
        '-L', '54321:db.internal:3306',
        '-p', '2222',
        '-o', 'StrictHostKeyChecking=accept-new',
        '-o', 'ExitOnForwardFailure=yes',
        '-i', '/home/me/.ssh/id_ed25519',
        'deploy@bastion.example.com',
    ]);
});

it('forwards to an explicit target host instead of the connection host', function () {
    $connection = new Connection(name: 'alfa', driver: 'pgsql', host: '127.0.0.1', port: 5432, sshHost: 'vps');

    expect((new SshTunnelService)->command($connection, 54321, '172.18.0.5')[3])->toBe('54321:172.18.0.5:5432');
});

it('builds a docker inspect command over the same ssh options', function () {
    $connection = new Connection(
        name: 'alfa',
        driver: 'pgsql',
        port: 5432,
        sshHost: 'vps',
        sshPort: 2222,
        sshUsername: 'deploy',
        sshPrivateKey: '/k',
        dockerContainer: "pg'x",
    );

    $command = (new SshTunnelService)->dockerInspectCommand($connection);

    expect(array_slice($command, 0, 8))->toBe([
        'ssh',
        '-p', '2222',
        '-o', 'StrictHostKeyChecking=accept-new',
        '-i', '/k',
        'deploy@vps',
    ])->and($command[8])
        ->toContain("docker container inspect -f '{{.Id}}' 'pg'\\''x' 2>/dev/null")
        ->toContain("docker ps -q --no-trunc -f 'name=^/?pg'\\''x' | head -n 1")
        ->toContain("echo 'No such container: pg'\\''x' >&2; exit 1")
        ->toContain('docker network inspect -f "{{with index .Containers \"$c\"}}docker_gwbridge={{.IPv4Address}}{{end}}" docker_gwbridge');
});

it('escapes regex metacharacters in the container name prefix filter', function () {
    $connection = new Connection(name: 'alfa', driver: 'pgsql', sshHost: 'vps', dockerContainer: 'app.v2');
    $command = (new SshTunnelService)->dockerInspectCommand($connection);

    expect(end($command))->toContain("-f 'name=^/?app\\.v2'");
});

it('resolves a swarm task by name prefix through the remote shell', function () {
    $connection = new Connection(name: 'alfa', driver: 'pgsql', sshHost: 'vps', dockerContainer: 'postgresql_postgresql');
    $command = (new SshTunnelService)->dockerInspectCommand($connection);
    $script = end($command);

    // Fake docker: exact name unknown, the prefix filter matches the swarm task.
    $bin = sys_get_temp_dir().'/db-cli-fake-docker-'.getmypid();
    @mkdir($bin);
    file_put_contents("{$bin}/docker", <<<'SH'
        #!/bin/sh
        case "$*" in
          "container inspect -f {{.Id}} postgresql_postgresql") echo "Error: No such container" >&2; exit 1 ;;
          "ps -q --no-trunc -f name=^/?postgresql_postgresql") echo abc123 ;;
          "container inspect -f "*" abc123") echo "pg_net=10.0.1.5 " ;;
          *"index .Containers \"abc123\""*" docker_gwbridge") echo "docker_gwbridge=172.18.0.5/16" ;;
          *) echo "unexpected: $*" >&2; exit 2 ;;
        esac
        SH);
    chmod("{$bin}/docker", 0755);

    $process = new Process(['sh', '-c', $script], env: ['PATH' => $bin.PATH_SEPARATOR.getenv('PATH')]);
    $process->run();

    expect($process->getErrorOutput())->toBe('')
        ->and((new SshTunnelService)->pickContainerIp($process->getOutput()))->toBe('172.18.0.5');
});

it('picks the host-reachable container ip', function (string $output, ?string $ip) {
    expect((new SshTunnelService)->pickContainerIp($output))->toBe($ip);
})->with([
    'single network' => ['bridge=172.17.0.2 ', '172.17.0.2'],
    'first network wins' => ['coolify=10.0.1.4 app=10.0.2.4 ', '10.0.1.4'],
    'swarm: gwbridge over overlay' => ["pg_net=10.0.1.5 ingress=10.0.0.9 \ndocker_gwbridge=172.18.0.5/16", '172.18.0.5'],
    'missing gwbridge entry' => ["host= bridge=172.17.0.2 \ndocker_gwbridge=", '172.17.0.2'],
    'no ip' => ['host= ', null],
]);

it('explains why a docker container could not be resolved', function (string $stderr, string $reason) {
    expect(SshTunnelException::containerUnresolved('pg', 'vps', $stderr)->getMessage())
        ->toBe("Docker container \"pg\" on vps: {$reason}");
})->with([
    ['Error: No such object: pg', 'not found'],
    ['permission denied while trying to connect to the Docker daemon socket', 'permission denied (is the SSH user in the docker group?)'],
    ['', 'has no IP address (is it attached to a Docker network?)'],
]);

it('builds an ssh command without a key or username, defaulting the ssh port to 22', function () {
    $connection = new Connection(
        name: 'alfa',
        driver: 'mysql',
        host: 'db.internal',
        port: 3306,
        sshHost: 'bastion.example.com',
    );

    $command = (new SshTunnelService)->command($connection, 54321);

    expect($command)->toBe([
        'ssh', '-N',
        '-L', '54321:db.internal:3306',
        '-p', '22',
        '-o', 'StrictHostKeyChecking=accept-new',
        '-o', 'ExitOnForwardFailure=yes',
        'bastion.example.com',
    ]);
});
