<?php

namespace App\Commands\Connections;

use App\DTOs\Connection;
use App\Exceptions\UnsafeQueryException;
use App\Services\ConnectionService;
use App\Services\DatabaseService;
use LaravelZero\Framework\Commands\Command;

class ImportQueryCommand extends Command
{
    protected $signature = 'connections:import-query
        {source : Saved connection profile to read the credentials from}
        {sql : Read-only query returning one row per profile. Columns: name (required), driver, host, port, database, username, password, ssh_host, ssh_port, ssh_username, ssh_private_key, docker_container}
        {--name= : Profile name when the query returns a single row (instead of a "name" column)}
        {--set=* : Default for a column the query does not return, e.g. --set=driver=pgsql --set=ssh_host=bastion}
        {--database= : Override the source profile\'s database}
        {--limit=1000 : Row cap appended when the query has no LIMIT}
        {--force : Overwrite existing profiles (otherwise they are skipped)}';

    protected $description = 'Create connection profiles from the rows of a query run on another connection (credentials never hit the shell)';

    public function handle(ConnectionService $connections, DatabaseService $database): int
    {
        $source = $connections->getOrFail((string) $this->argument('source'));

        if ($override = $this->option('database')) {
            $source = $source->withDatabase((string) $override);
        }

        try {
            $rows = $database->query($database->connect($source), (string) $this->argument('sql'), (int) $this->option('limit'));
        } catch (UnsafeQueryException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($rows === []) {
            $this->components->warn('The query returned no rows.');

            return self::FAILURE;
        }

        $nameOption = (string) $this->option('name');

        if ($nameOption !== '' && count($rows) > 1) {
            $this->components->error('--name needs a query that returns a single row; return a "name" column instead.');

            return self::FAILURE;
        }

        $defaults = [];

        foreach ((array) $this->option('set') as $pair) {
            [$key, $value] = array_pad(explode('=', (string) $pair, 2), 2, null);

            if ($value === null || trim($key) === '') {
                $this->components->error("Invalid --set \"{$pair}\". Use key=value.");

                return self::FAILURE;
            }

            $defaults[strtolower(trim($key))] = $value;
        }

        $saved = 0;

        foreach ($rows as $index => $row) {
            $row = array_filter(array_change_key_case($row), static fn ($value) => $value !== null && $value !== '') + $defaults;
            $name = trim($nameOption !== '' ? $nameOption : (string) ($row['name'] ?? ''));

            if ($name === '' || str_contains($name, '.')) {
                $this->components->warn("Row {$index}: missing or invalid \"name\" column (dots are not allowed), skipped.");

                continue;
            }

            // ponytail: target driver defaults to the source's; sqlite sources default to mysql.
            $row += ['driver' => $source->driver === 'sqlite' ? 'mysql' : $source->driver];
            $connection = Connection::fromArray($name, $row);

            if ($connections->get($name) && ! $this->option('force')) {
                $this->components->warn("\"{$name}\" already exists, skipped (use --force to overwrite).");

                continue;
            }

            $connections->save($connection);
            $saved++;

            // Never echo username/password: they came from the database, not from the user.
            $this->components->info("\"{$name}\" → {$connection->driver}://{$connection->host}:{$connection->port}/{$connection->database}");
        }

        $this->line("{$saved} profile(s) saved to {$connections->path()}");

        return $saved > 0 ? self::SUCCESS : self::FAILURE;
    }
}
