<?php

use App\DTOs\Connection;
use App\Services\ConnectionService;

beforeEach(function () {
    $this->originalHome = getenv('HOME');
    $this->tempHome = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('db-cli-test-');
    mkdir($this->tempHome);
    putenv('HOME='.$this->tempHome);

    $file = $this->tempHome.DIRECTORY_SEPARATOR.'registry.sqlite';
    $pdo = new PDO('sqlite:'.$file);
    $pdo->exec('CREATE TABLE tenants (code TEXT, u TEXT, p TEXT, h TEXT, port INT, d TEXT)');
    $pdo->exec("INSERT INTO tenants VALUES ('ACME', 'acme_user', 'p\$ss!#@', '10.0.0.7', 3307, 'acme_db'), ('GLOBEX', 'globex_user', 'x', '10.0.0.8', 3306, 'globex_db')");

    (new ConnectionService)->save(new Connection(name: 'registry', driver: 'sqlite', database: $file));
});

afterEach(function () {
    putenv($this->originalHome === false ? 'HOME' : "HOME={$this->originalHome}");
});

it('creates one profile per row from another connection', function () {
    $sql = "SELECT lower(code) || '-prod' AS name, h AS host, port, d AS database, u AS username, p AS password FROM tenants";

    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => $sql])
        ->doesntExpectOutputToContain('p$ss!#@')
        ->assertSuccessful();

    $acme = (new ConnectionService)->getOrFail('acme-prod');

    expect($acme->driver)->toBe('mysql')
        ->and($acme->host)->toBe('10.0.0.7')
        ->and($acme->port)->toBe(3307)
        ->and($acme->database)->toBe('acme_db')
        ->and($acme->username)->toBe('acme_user')
        ->and($acme->password)->toBe('p$ss!#@')
        ->and((new ConnectionService)->get('globex-prod'))->not->toBeNull();
});

it('takes the name and column defaults from options', function () {
    $this->artisan('connections:import-query', [
        'source' => 'registry',
        'sql' => "SELECT h AS host, d AS database FROM tenants WHERE code = 'ACME'",
        '--name' => 'acme',
        '--set' => ['driver=pgsql', 'port=5433', 'ssh_host=bastion'],
    ])->assertSuccessful();

    $acme = (new ConnectionService)->getOrFail('acme');

    expect($acme->driver)->toBe('pgsql')
        ->and($acme->host)->toBe('10.0.0.7')
        ->and($acme->port)->toBe(5433)
        ->and($acme->sshHost)->toBe('bastion');

    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => 'SELECT h AS host FROM tenants', '--name' => 'x'])->assertFailed();
    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => 'SELECT h AS host FROM tenants', '--set' => ['oops']])->assertFailed();
});

it('skips existing profiles unless forced', function () {
    (new ConnectionService)->save(new Connection(name: 'acme', driver: 'mysql', host: 'old'));
    $sql = "SELECT 'acme' AS name, h AS host FROM tenants WHERE code = 'ACME'";

    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => $sql])->assertFailed();
    expect((new ConnectionService)->getOrFail('acme')->host)->toBe('old');

    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => $sql, '--force' => true])->assertSuccessful();
    expect((new ConnectionService)->getOrFail('acme')->host)->toBe('10.0.0.7');
});

it('rejects rows without a name and write queries', function () {
    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => 'SELECT h AS host FROM tenants'])->assertFailed();
    $this->artisan('connections:import-query', ['source' => 'registry', 'sql' => 'DELETE FROM tenants'])->assertFailed();
});
