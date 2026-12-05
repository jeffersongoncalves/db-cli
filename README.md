<div class="filament-hidden">

![db-cli](https://raw.githubusercontent.com/jeffersongoncalves/db-cli/main/art/jeffersongoncalves-db-cli.png)

</div>

# db-cli

[![Buy Me A Coffee](https://img.shields.io/badge/Buy%20Me%20A%20Coffee-support-FFDD00?style=flat-square&logo=buy-me-a-coffee&logoColor=black)](https://buymeacoffee.com/jeffersongoncalves)

CLI to inspect and query relational databases (MySQL, PostgreSQL, SQLite)
through named connection profiles, with table/json/csv output. Built to pair
with an LLM doing schema exploration — describe a table, sample rows, run a
read-only query — without hand-rolling a PHP script per database each time.

Built with [Laravel Zero](https://laravel-zero.com) and modeled on the other
CLIs in this monorepo.

<p align="center">
  <a href="https://github.com/jeffersongoncalves/db-cli/actions"><img src="https://github.com/jeffersongoncalves/db-cli/actions/workflows/tests.yml/badge.svg" alt="Tests" /></a>
  <a href="https://packagist.org/packages/jeffersongoncalves/db-cli"><img src="https://img.shields.io/packagist/dt/jeffersongoncalves/db-cli" alt="Total Downloads" /></a>
  <a href="https://github.com/jeffersongoncalves/db-cli/blob/main/LICENSE"><img src="https://img.shields.io/github/license/jeffersongoncalves/db-cli" alt="License" /></a>
  <img src="https://img.shields.io/badge/php-%3E%3D8.3-8892BF" alt="PHP 8.3+" />
</p>

## Requirements

- PHP `^8.3` with `ext-pdo` (plus the driver you need: `pdo_mysql`, `pdo_pgsql`, `pdo_sqlite`)

## Install

### Global (recommended)

```bash
composer global require jeffersongoncalves/db-cli
```

The binary `db` will be on your `PATH` as long as Composer's global
`vendor/bin` is in it.

### From source

```bash
git clone https://github.com/jeffersongoncalves/db-cli.git
cd db-cli
composer install
```

## Usage

### Update

```bash
db self-update
```

### Connection profiles

Profiles are saved to `~/.db-cli/config.json` (mode `0600`).

```bash
db connections:add            # interactive: name, driver, host, port, database, user, password
db connections:list
db connections:remove alfa
```

To import a profile from a connection URL (e.g. TablePlus "Copy as URL"),
run `connections:import` without arguments and paste the URL at the masked
prompt, which keeps the password out of your shell history and process list.
You can also pass the URL as an argument, wrapped in **single quotes**: inside
double quotes the shell expands `$...` in the password (`pass_$Abc1` becomes
`pass_`). The profile name comes from the URL's `?name=` parameter unless you
pass one; other parameters are ignored. Raw `#`, `@`, `/` and `$` in the
password are fine, but a raw `?` after a raw `@` (e.g. `a@b?c`) is not:
percent-encode it as `%3F`.

```bash
db connections:import            # paste the URL at the prompt (recommended)
db connections:import 'mysql://user:pa$$@host:3306/app?name=BANCO%20-%20Nuvem'
db connections:import 'postgresql://app:secret@10.0.0.5:5432/app' prod --force
```

When credentials live in another database (e.g. a tenant registry), create
profiles straight from a read-only query run on an existing profile with
`connections:import-query`. Each row becomes one profile; alias the columns to
`name`, `driver`, `host`, `port`, `database`, `username`, `password`,
`ssh_host`, `ssh_port`, `ssh_username`, `ssh_private_key` or
`docker_container`. The credentials go from database to config file without
touching the shell, and passwords are never printed. `--name` names the profile
when the query returns a single row, `--set=key=value` (repeatable) fills
columns the query does not return, the driver defaults to the source's, and
existing profiles are skipped unless you pass `--force`.

```bash
# one profile per tenant
db connections:import-query registry \
    "SELECT CONCAT(LOWER(code), '-prod') AS name, db_host AS host, db_port AS port,
            db_name AS \`database\`, db_user AS username, db_pass AS password FROM tenants"

# a single tenant, name and SSH bastion given as options
db connections:import-query registry \
    "SELECT db_host AS host, db_name AS \`database\`, db_user AS username, db_pass AS password
     FROM tenants WHERE code = 'ACME'" \
    --name=acme-prod --set=ssh_host=bastion.example.com --set=ssh_username=deploy
```

To connect through an SSH bastion (mysql/pgsql only), answer yes to
"Connect through an SSH tunnel?" during `connections:add`, or pass the
`--ssh-host`/`--ssh-port`/`--ssh-username`/`--ssh-private-key` options.
`host`/`port` stay the database's real address as seen from the bastion;
the CLI opens a local port forward through the system `ssh` client (so your
`~/.ssh/config`, agent and keys apply as usual) and tears it down when the
command exits. Requires an `ssh` client on `PATH`.

```bash
db connections:add prod --driver=pgsql --host=127.0.0.1 --port=5432 \
    --username=app --ssh-host=bastion.example.com --ssh-username=deploy \
    --ssh-private-key=~/.ssh/id_ed25519
```

If the database runs in a Docker container with no published port (Coolify,
Dokploy, ...), add `--docker-container=<name>`. On every connect the CLI runs
`docker inspect` over the same SSH connection to get the container's IP and
forwards to it instead of `--host`, so the profile keeps working when the
container is recreated. If no container has that exact name, the first running
container whose name starts with it is used, so a Docker Swarm service name
(`<stack>_<service>`) matches its current task. The `docker_gwbridge` IP is
preferred (swarm overlay IPs are not reachable from the host); otherwise, on
several networks, the first IP is used. The SSH user must be allowed to run `docker` without sudo (for
example, by being in the `docker` group).

```bash
db connections:add prod --driver=pgsql --port=5432 --username=app \
    --ssh-host=vps.example.com --ssh-username=deploy --docker-container=my-postgres
```

### Explore a database

```bash
db tables alfa
db describe alfa users
db sample alfa users
db sample alfa users --column=role --distinct
```

### Run a read-only query

```bash
db query alfa "select id, email from users where active = 1"
db query alfa "select * from orders" --limit=50 --format=json
```

`query` only accepts `SELECT` / `SHOW` / `DESCRIBE` / `EXPLAIN` / `WITH` /
`PRAGMA`, rejects stacked statements (`a; b`), and appends a `LIMIT` when the
query doesn't already have one — this CLI is meant for read-only exploration,
including against production databases.

### Benchmark a query

```bash
db benchmark alfa "select * from orders where status = 'open'" --runs=20
db benchmark alfa --file=queries.sql --runs=20 --warmup=2 --format=json
```

Runs the statement `--runs` times (plus `--warmup` discarded runs to prime
caches) and reports min/avg/median/max in milliseconds, plus the row count.
`--file` accepts a `.sql` file with one or more `;`-terminated statements;
a `-- label` comment on a statement names it in the output, otherwise
statements are labeled `q1`, `q2`, ... Same read-only restriction as `query`.

### Output formats

Every read command accepts `--format=table|json|csv` (default `table`).
`json` is the format to reach for when piping results to an LLM or another
program.

## Development

```bash
composer install
composer test       # Pest tests + Pint lint
composer lint        # Auto-fix style
composer phpstan      # Static analysis
composer build        # Build the PHAR into builds/db
```

## License

MIT © Jefferson Goncalves
